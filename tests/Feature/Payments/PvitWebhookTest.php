<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * PVit does not sign its notifications: the payload is only a hint. The state
 * and the amount always come from the PVit status API. Whatever we conclude,
 * PVit expects an HTTP 200 echoing transactionId and code, or it marks the
 * notification as failed (docs.mypvit.pro/fr/webhooks/status).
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
        $payment->operator = 'AIRTEL_MONEY';
        $payment->save();

        return [$quote, $payment];
    }

    private function fakeStatus(string $status, float $amount, string $reference): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/STATUSCODE/status*' => $this->statusResponse($status, $amount, $reference),
        ]);
    }

    /** @var list<MessageLogged> */
    private array $logged = [];

    private function captureLogs(): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = $e;
        });
    }

    /** @return array<string, mixed>|null context of the first entry with this message */
    private function logContext(string $message): ?array
    {
        foreach ($this->logged as $entry) {
            if ($entry->message === $message) {
                return $entry->context;
            }
        }

        return null;
    }

    private function allLogs(): string
    {
        return json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $this->logged), JSON_THROW_ON_ERROR);
    }

    private function assertAcknowledged(TestResponse $response, int|string $code = 200, string $transactionId = 'PAY23102400001'): void
    {
        $response->assertOk()->assertExactJson(['transactionId' => $transactionId, 'responseCode' => $code]);
    }

    private function notify(string $reference, string $status = 'SUCCESS', float $amount = 50000, string $token = 'webhook-token-test', int|string $code = 200, string $transactionId = 'PAY23102400001'): TestResponse
    {
        return $this->postJson('/notify/pvit/' . $token, [
            'transactionId' => $transactionId,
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
            && $r['accountOperationCode'] === 'ACC_AIRTEL'
            && $r['transactionOperation'] === 'PAYMENT'
            && $r->header('X-Secret') === [$this->pvitSecret]);
    }

    public function test_a_forged_success_is_not_trusted_when_pvit_says_pending(): void
    {
        [$quote, $payment] = $this->pendingQuotePayment('RSFORGED');
        $this->fakeStatus('PENDING', 50000, 'RSFORGED');

        $this->assertAcknowledged($this->notify('RSFORGED', 'SUCCESS'));

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_ambiguous_status_leaves_the_payment_pending(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSAMBIG');
        $this->fakeStatus('AMBIGUOUS', 50000, 'RSAMBIG');

        $this->assertAcknowledged($this->notify('RSAMBIG'));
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

        $this->assertAcknowledged($this->notify('RSLOW', amount: 50000));
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_status_for_another_reference_is_not_trusted(): void
    {
        [, $payment] = $this->pendingQuotePayment('RSMINE');
        $this->fakeStatus('SUCCESS', 50000, 'RSOTHER');

        $this->assertAcknowledged($this->notify('RSMINE'));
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

    public function test_unknown_reference_is_acknowledged_without_calling_pvit(): void
    {
        Http::fake();

        $this->assertAcknowledged($this->notify('RSUNKNOWN'));
        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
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

        $this->assertAcknowledged($this->notify('RSDOWN'));
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    /**
     * Every settlement outcome gets the same acknowledgement, echoing what PVit
     * sent (never a hard-coded 200); the outcome only goes to the log.
     */
    #[DataProvider('everyOutcome')]
    public function test_every_outcome_is_acknowledged_with_the_echo_of_what_pvit_sent(string $outcome): void
    {
        $this->captureLogs();
        $reference = $this->arrangeOutcome($outcome);

        $response = $this->notify($reference, code: 4217, transactionId: 'PVTX' . strtoupper(str_replace('_', '', $outcome)));

        $this->assertAcknowledged($response, 4217, 'PVTX' . strtoupper(str_replace('_', '', $outcome)));
        $this->assertSame($outcome, $this->logContext('PVit webhook settled')['outcome'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function everyOutcome(): array
    {
        $outcomes = ['paid', 'already_settled', 'declined', 'not_confirmed', 'provider_unavailable', 'amount_mismatch', 'unknown_reference', 'invalid_state'];

        return array_combine($outcomes, array_map(fn (string $o) => [$o], $outcomes));
    }

    private function arrangeOutcome(string $outcome): string
    {
        $reference = substr('RS' . strtoupper(str_replace('_', '', $outcome)), 0, 20); // max:20
        if ($outcome === 'unknown_reference') {
            Http::fake();

            return $reference;
        }

        [, $payment] = $this->pendingQuotePayment($reference);
        match ($outcome) {
            'paid' => $this->fakeStatus('SUCCESS', 50000, $reference),
            'declined' => $this->fakeStatus('FAILED', 50000, $reference),
            'not_confirmed' => $this->fakeStatus('PENDING', 50000, $reference),
            'amount_mismatch' => $this->fakeStatus('SUCCESS', 100, $reference),
            'provider_unavailable' => Http::fake(fn () => throw new ConnectionException('timeout')),
            'already_settled', 'invalid_state' => $this->fakeStatus('SUCCESS', 50000, $reference),
        };
        if (in_array($outcome, ['already_settled', 'invalid_state'], true)) {
            $payment->status = $outcome === 'already_settled' ? PaymentStatus::Paid->value : PaymentStatus::Cancelled->value;
            $payment->save();
        }

        return $reference;
    }

    public function test_a_code_sent_as_a_string_is_echoed_as_received(): void
    {
        $this->pendingQuotePayment('RSSTRING');
        $this->fakeStatus('SUCCESS', 50000, 'RSSTRING');

        $this->assertAcknowledged($this->notify('RSSTRING', code: '200'), '200');
    }

    public function test_every_call_is_logged_on_entry_with_the_answer_and_the_outcome(): void
    {
        $this->captureLogs();
        $this->pendingQuotePayment('RSLOGGED');
        $this->fakeStatus('SUCCESS', 50000, 'RSLOGGED');

        $this->notify('RSLOGGED', code: 201);

        $this->assertSame([
            'merchant_reference_id' => 'RSLOGGED',
            'transaction_id' => 'PAY23102400001',
            'status' => 'SUCCESS',
            'code' => '201',
            'content_type' => 'application/json',
        ], $this->logContext('PVit webhook received'));
        $this->assertSame(200, $this->logContext('PVit webhook answered')['http_status'] ?? null);
        $this->assertSame(['merchant_reference_id' => 'RSLOGGED', 'outcome' => 'paid'], $this->logContext('PVit webhook settled'));
    }

    public function test_a_wrong_token_is_logged(): void
    {
        Http::fake();
        $this->captureLogs();

        $this->notify('RSTOKEN', token: 'guessed-token')->assertNotFound();

        $this->assertNotNull($this->logContext('PVit webhook rejected: wrong token'));
    }

    /**
     * Anyone can call the URL: without the token, nothing the caller chose is
     * logged, and at most 5 lines a minute, so the log cannot be flooded.
     */
    public function test_calls_without_the_token_cannot_flood_the_log(): void
    {
        Http::fake();
        $this->captureLogs();

        for ($i = 0; $i < 20; $i++) {
            $this->notify('RSFLOOD' . $i, token: 'guessed-token')->assertNotFound();
        }

        $this->assertCount(5, $this->logged);
        $this->assertStringNotContainsString('RSFLOOD', $this->allLogs());
    }

    /** Guzzle ends a transport error with the URL, which holds our account and URL codes. */
    public function test_a_network_error_does_not_log_the_status_url(): void
    {
        $this->captureLogs();
        $this->pendingQuotePayment('RSNETLOG');
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out for https://api.pvit.test/STATUSCODE/status?transactionId=RSNETLOG&accountOperationCode=ACC_TEST'
        ));

        $this->assertAcknowledged($this->notify('RSNETLOG'));

        $logs = $this->allLogs();
        $this->assertStringContainsString('cURL error 28', $logs);
        $this->assertStringNotContainsString('STATUSCODE', $logs);
        $this->assertStringNotContainsString('ACC_TEST', $logs);
    }

    public function test_a_malformed_notification_is_logged(): void
    {
        Http::fake();
        $this->captureLogs();

        $this->postJson('/notify/pvit/webhook-token-test', ['merchantReferenceId' => 'RS<script>', 'code' => ['x']])->assertStatus(400);

        $this->assertNotNull($this->logContext('PVit webhook received'));
        $this->assertNull($this->logContext('PVit webhook received')['code']);
        $this->assertSame(400, $this->logContext('PVit webhook answered')['http_status'] ?? null);
    }

    public function test_the_token_and_the_payer_never_reach_the_logs(): void
    {
        $this->captureLogs();
        $this->pendingQuotePayment('RSPRIVATE');
        $this->fakeStatus('SUCCESS', 50000, 'RSPRIVATE');

        $this->notify('RSPRIVATE');
        $this->notify('RSPRIVATE', token: 'guessed-token');

        $logs = $this->allLogs();
        $this->assertStringNotContainsString('webhook-token-test', $logs);
        $this->assertStringNotContainsString('guessed-token', $logs);
        $this->assertStringNotContainsString('074111111', $logs, 'customerID is the payer phone number.');
    }
}
