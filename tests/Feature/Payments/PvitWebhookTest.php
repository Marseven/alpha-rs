<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * PVit does not sign its notifications: the payload is only a hint. The state
 * and the amount always come from the PVit status API, and PVit expects an
 * acknowledgement echoing transactionId and code.
 */
class PvitWebhookTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
    }

    /** @return array{0: Quote, 1: Payment} */
    private function pendingQuotePayment(string $reference, string $amount = '50000'): array
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $payment = $this->makePayment([
            'reference' => $reference,
            'quote_id' => $quote->id,
            'customer_id' => $owner->id,
            'amount' => $amount,
        ]);

        return [$quote, $payment];
    }

    private function fakeStatus(string $status, float $amount, string $reference): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/STATUSCODE/status*' => $this->statusResponse($status, $amount, $reference),
        ]);
    }

    private function notify(string $reference, string $status = 'SUCCESS', float $amount = 50000, string $token = 'webhook-token-test', int|string $code = 200): TestResponse
    {
        return $this->postJson('/notify/pvit/' . $token, [
            'transactionId' => 'PAY23102400001',
            'merchantReferenceId' => $reference,
            'status' => $status,
            'amount' => $amount,
            'customerID' => '074111111',
            'fees' => 3.5,
            'totalAmount' => $amount + 3.5,
            'chargeOwner' => 'CUSTOMER',
            'transactionOperation' => 'PAYMENT',
            'code' => $code,
            'operator' => 'AIRTEL_MONEY',
            'accountOperationCode' => 'ACC_TEST',
        ]);
    }

    public function test_confirmed_payment_is_settled_and_acknowledged_with_an_echo(): void
    {
        [$quote, $payment] = $this->pendingQuotePayment('RSPAIDOK');
        $this->fakeStatus('SUCCESS', 50000, 'RSPAIDOK');

        $this->notify('RSPAIDOK', code: 201)
            ->assertOk()
            ->assertExactJson(['transactionId' => 'PAY23102400001', 'responseCode' => 201]);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->status);
        $this->assertSame('PAY23102400001', $payment->transaction_id);
        $this->assertSame('AIRTEL_MONEY', $payment->operator);
        $this->assertSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_status_inquiry_uses_our_reference_and_operation_account(): void
    {
        $this->pendingQuotePayment('RSINQUIRY');
        $this->fakeStatus('SUCCESS', 50000, 'RSINQUIRY');

        $this->notify('RSINQUIRY')->assertOk();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.pvit.test/STATUSCODE/status?')
            && $r->method() === 'GET'
            && $r['transactionId'] === 'RSINQUIRY'
            && $r['accountOperationCode'] === 'ACC_TEST'
            && $r['transactionOperation'] === 'PAYMENT'
            && $r->header('X-Secret') === [$this->pvitSecret]);
    }

    public function test_a_forged_success_is_not_trusted_when_pvit_says_pending(): void
    {
        [$quote, $payment] = $this->pendingQuotePayment('RSFORGED');
        $this->fakeStatus('PENDING', 50000, 'RSFORGED');

        $this->notify('RSFORGED', 'SUCCESS')->assertStatus(503);

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_ambiguous_status_leaves_the_payment_pending(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSAMBIG');
        $this->fakeStatus('AMBIGUOUS', 50000, 'RSAMBIG');

        $this->notify('RSAMBIG')->assertStatus(503);
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_failed_payment_is_refused_and_acknowledged(): void
    {
        [$quote, $payment] = $this->pendingQuotePayment('RSFAILED');
        $this->fakeStatus('FAILED', 50000, 'RSFAILED');

        $this->notify('RSFAILED', 'FAILED')
            ->assertOk()
            ->assertJson(['transactionId' => 'PAY23102400001', 'responseCode' => 200]);

        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_confirmed_amount_lower_than_expected_is_rejected(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSLOW', '50000');
        $this->fakeStatus('SUCCESS', 100, 'RSLOW');

        $this->notify('RSLOW', amount: 50000)->assertStatus(422);
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_status_for_another_reference_is_not_trusted(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSMINE');
        $this->fakeStatus('SUCCESS', 50000, 'RSOTHER');

        $this->notify('RSMINE')->assertStatus(503);
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_replayed_notification_is_idempotent(): void
    {
        $this->pendingQuotePayment('RSTWICE');
        $this->fakeStatus('SUCCESS', 50000, 'RSTWICE');

        $this->notify('RSTWICE')->assertOk();
        $this->notify('RSTWICE')->assertOk()->assertJson(['responseCode' => 200]);

        $this->assertSame(1, Payment::where('reference', 'RSTWICE')->count());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/status')));
    }

    public function test_unknown_reference_is_rejected_without_calling_pvit(): void
    {
        Http::fake();

        $this->notify('RSUNKNOWN')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_wrong_token_is_rejected_without_calling_pvit(): void
    {
        Http::fake();
        [, $payment] = $this->pendingQuotePayment('RSTOKEN');

        $this->notify('RSTOKEN', token: 'guessed-token')->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_webhook_is_closed_when_no_token_is_configured(): void
    {
        Http::fake();
        config(['services.pvit.webhook_token' => null]);
        $this->pendingQuotePayment('RSNOTOKEN');

        $this->notify('RSNOTOKEN', token: 'anything')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_malformed_notification_is_a_bad_request(): void
    {
        Http::fake();

        $this->postJson('/notify/pvit/webhook-token-test', ['merchantReferenceId' => 'RS<script>'])
            ->assertStatus(400);
        // Without Accept: application/json, it must not redirect either.
        $this->post('/notify/pvit/webhook-token-test', ['status' => 'SUCCESS'])
            ->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_pvit_unreachable_leaves_the_payment_pending(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSDOWN');
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->notify('RSDOWN')->assertStatus(503);
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }
}
