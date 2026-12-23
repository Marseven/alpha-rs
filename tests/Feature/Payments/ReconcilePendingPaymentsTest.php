<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * PVit: "never consider a transaction failed or successful based only on the
 * absence of a callback" — pending payments are re-checked with the status
 * API, and the ones nobody can confirm after a day are expired.
 */
class ReconcilePendingPaymentsTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
    }

    private function pendingPayment(string $reference, int $minutesAgo, ?int $quoteId = null): Payment
    {
        $payment = $this->makePayment(['reference' => $reference, 'quote_id' => $quoteId, 'amount' => '50000']);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subMinutes($minutesAgo), 'operator' => 'AIRTEL_MONEY']);

        return $payment;
    }

    private function fakeStatuses(array $byReference): void
    {
        Http::fake(function (Request $request) use ($byReference) {
            if (str_contains($request->url(), '/renew-secret')) {
                return $this->secretResponse();
            }
            $reference = $request['transactionId'];

            return isset($byReference[$reference])
                ? $this->statusResponse($byReference[$reference], 50000, $reference)
                : Http::response(['message' => 'Transaction not found'], 404);
        });
    }

    public function test_a_lost_webhook_is_caught_up(): void
    {
        $quote = $this->makeQuote($this->makeUser());
        $payment = $this->pendingPayment('RSLOSTHOOK', 10, $quote->id);
        $this->fakeStatuses(['RSLOSTHOOK' => 'SUCCESS']);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_a_declined_payment_is_refused(): void
    {
        $payment = $this->pendingPayment('RSDECLINE', 10);
        $this->fakeStatuses(['RSDECLINE' => 'FAILED']);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
    }

    public function test_a_very_recent_payment_is_left_to_its_webhook(): void
    {
        $this->pendingPayment('RSJUSTNOW', 1);
        $this->fakeStatuses(['RSJUSTNOW' => 'SUCCESS']);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_payment_still_pending_at_pvit_stays_pending(): void
    {
        $payment = $this->pendingPayment('RSSTILL', 120);
        $this->fakeStatuses(['RSSTILL' => 'PENDING']);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_a_payment_unconfirmed_after_a_day_is_expired(): void
    {
        // Typically a legacy Singpay/E-Billing charge PVit has never heard of.
        $payment = $this->pendingPayment('LEGACY01', 60 * 25);
        $this->fakeStatuses([]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Cancelled->value, (int) $payment->status);
        $this->assertNotNull($payment->expired_at);
    }

    public function test_reconciliation_is_scheduled_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'payments:reconcile'));

        $this->assertNotNull($event, 'payments:reconcile must be scheduled.');
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt, 'A killed run must not block reconciliation for a day.');
    }

    public function test_profile_page_no_longer_deletes_pending_payments(): void
    {
        // A late webhook must still find its payment ("Unknown reference" otherwise).
        $owner = $this->makeUser();
        $payment = $this->makePayment(['reference' => 'RSOLDPENDING', 'customer_id' => $owner->id]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHours(3)]);

        $this->actingAs($owner)->get('/profil')->assertOk();

        $this->assertNotNull(Payment::find($payment->id));
    }

    /** Security review: a slow PVit must not keep one run going for ever. */
    public function test_a_run_stops_when_its_time_budget_is_spent(): void
    {
        foreach (['RSSLOW1', 'RSSLOW2', 'RSSLOW3'] as $reference) {
            $this->pendingPayment($reference, 10);
        }
        $statusCalls = 0;
        Http::fake(function (Request $request) use (&$statusCalls) {
            if (str_contains($request->url(), '/renew-secret')) {
                return $this->secretResponse();
            }
            $statusCalls++;
            $this->travel(3)->minutes(); // each inquiry is slow

            return $this->statusResponse('PENDING', 50000, $request['transactionId']);
        });

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(2, $statusCalls);
    }

    /** Code review: an outage must not expire payments a client may have paid. */
    public function test_a_payment_is_not_expired_while_pvit_is_unavailable(): void
    {
        $payment = $this->pendingPayment('RSOUTAGE', 60 * 25);
        Http::fake(fn (Request $request) => str_contains($request->url(), '/renew-secret')
            ? $this->secretResponse()
            : Http::response(['message' => 'Service unavailable'], 503));

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_a_payment_unconfirmed_for_a_week_is_expired_even_during_an_outage(): void
    {
        $payment = $this->pendingPayment('RSOLDOUTAGE', 60 * 24 * 8);
        Http::fake(fn (Request $request) => str_contains($request->url(), '/renew-secret')
            ? $this->secretResponse()
            : Http::response(['message' => 'Service unavailable'], 503));

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Cancelled->value, (int) $payment->refresh()->status);
    }

    private function refusedPayment(string $reference, int $minutesAgo, ?int $quoteId = null): Payment
    {
        $payment = $this->pendingPayment($reference, $minutesAgo, $quoteId);
        Payment::whereKey($payment->id)->update(['status' => PaymentStatus::Refused->value]);

        return $payment;
    }

    private function statusCalls(): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/status'))->count();
    }

    /**
     * Security review: refused, then accepted on the same PVit page, but the
     * status API was down when the second notification came. Nothing else would
     * ever credit that client.
     */
    public function test_a_refused_payment_accepted_since_is_caught_up(): void
    {
        $quote = $this->makeQuote($this->makeUser());
        $payment = $this->refusedPayment('RSRETRIED', 60, $quote->id);
        $this->fakeStatuses(['RSRETRIED' => 'SUCCESS']);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_a_refused_payment_is_not_asked_about_at_every_run(): void
    {
        $payment = $this->refusedPayment('RSSTILLNO', 60);
        $this->fakeStatuses(['RSSTILLNO' => 'FAILED']);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(1, $this->statusCalls());

        $this->travel(31)->minutes();
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(2, $this->statusCalls());
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
    }

    public function test_an_older_or_unattributed_refusal_is_left_alone(): void
    {
        $this->refusedPayment('RSYESTERDAY', 60 * 25);
        $legacy = $this->refusedPayment('LEGACY02', 60);
        Payment::whereKey($legacy->id)->update(['operator' => null]);
        $this->fakeStatuses([]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Http::assertNothingSent();
    }
}
