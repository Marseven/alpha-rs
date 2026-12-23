<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * pvit:sandbox-payment validates the PVit go-live checklist on the lab
 * account: KYC, then a REST charge (in sandbox the payment link creates no
 * transaction), whose pending payment goes through the real settlement loop.
 * The production checkout stays on the payment link.
 */
class PvitSandboxPaymentTest extends TestCase
{
    use RefreshDatabase, ConfiguresPvit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
        config([
            'services.pvit.lab' => true,
            'services.pvit.url_code_payment' => 'PAYCODE',
            'services.pvit.url_code_kyc' => 'KYCCODE',
        ]);
        Sleep::fake();
    }

    /** @param  array<string, mixed>  $overrides */
    private function fakePvit(string $finalStatus = 'SUCCESS', float $confirmedAmount = 500, array $overrides = []): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/v2/KYCCODE/kyc*' => $overrides['kyc'] ?? Http::response(['data' => ['firstname' => 'John Doe']]),
            'api.pvit.test/v2/PAYCODE/rest*' => $overrides['rest'] ?? fn (Request $r) => Http::response([
                'status' => 'PENDING',
                'status_code' => '200',
                'operator' => 'AIRTEL_MONEY',
                'reference_id' => 'PAY23102400001',
                'merchant_reference_id' => $r['reference'],
                'merchant_operation_account_code' => 'ACC_TEST',
                'message' => 'Transaction initiée avec succès, en cours de traitement',
            ]),
            'api.pvit.test/STATUSCODE/status*' => fn (Request $r) => Http::response([
                'status' => $finalStatus,
                'amount' => $confirmedAmount,
                'fees' => 3.5,
                'operator' => 'AIRTEL_MONEY',
                'merchant_reference_id' => $r['transactionId'],
                'customer_account_number' => '074111111',
                'merchant_operation_account_code' => 'ACC_TEST',
            ]),
        ]);
    }

    /** @param  array<string, mixed>  $options */
    private function runCommand(int|string $amount = 500, string $msisdn = '074111111', array $options = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('pvit:sandbox-payment', ['amount' => $amount, 'msisdn' => $msisdn, '--wait' => 30, ...$options]);
    }

    /** The operator confirms the charge once KYC answered. */
    private function runConfirmed(int|string $amount = 500, string $msisdn = '074111111', array $options = []): \Illuminate\Testing\PendingCommand
    {
        return $this->runCommand($amount, $msisdn, $options)
            ->expectsConfirmation(sprintf('Débiter %s XAF sur %s ?', number_format((int) $amount, 0, ',', ' '), substr($msisdn, 0, 3) . '***' . substr($msisdn, -3)), 'yes');
    }

    public function test_it_refuses_to_run_outside_lab_mode(): void
    {
        config(['services.pvit.lab' => false]);
        Http::fake();

        $this->runCommand()->expectsOutputToContain('PVIT_LAB')->assertFailed();

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    /** @return array<string, array{int|string, string, array<string, mixed>}> */
    public static function invalidInputs(): array
    {
        return [
            'msisdn too short' => [500, '07411111', []],
            'msisdn not from Gabon' => [500, '+33612345678', []],
            'msisdn with letters' => [500, '07411111a', []],
            'operator not a code' => [500, '074111111', ['--operator' => 'airtel money']],
            'card, which has neither KYC nor REST charge' => [500, '074111111', ['--operator' => 'VISA_MASTERCARD']],
            'amount zero' => [0, '074111111', []],
            'amount not a number' => ['1e3', '074111111', []],
            'amount above the 5 000 XAF cap' => [5001, '074111111', []],
        ];
    }

    /** @param  array<string, mixed>  $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
    public function test_it_refuses_invalid_input_before_calling_pvit(int|string $amount, string $msisdn, array $options): void
    {
        Http::fake();

        $this->runCommand($amount, $msisdn, $options)->assertFailed();

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    public function test_it_refuses_to_run_without_the_rest_and_kyc_url_codes(): void
    {
        config(['services.pvit.url_code_payment' => null, 'services.pvit.url_code_kyc' => null]);
        Http::fake();

        $this->runCommand()->assertFailed();

        $this->assertSame(0, Payment::count());
    }

    public function test_it_shows_the_account_holder_given_by_kyc(): void
    {
        $this->fakePvit();

        $this->runConfirmed()->expectsOutputToContain('John Doe')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.pvit.test/v2/KYCCODE/kyc?')
            && $r->method() === 'GET'
            && $r['customerAccountNumber'] === '074111111'
            && $r['operatorCode'] === 'AIRTEL_MONEY'
            && $r->header('X-Secret') === [$this->pvitSecret]);
    }

    public function test_a_kyc_error_stops_before_any_charge(): void
    {
        $this->fakePvit(overrides: ['kyc' => Http::response(['message' => 'Customer not found'], 404)]);

        $this->runCommand()->assertFailed();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/rest'));
        $this->assertSame(0, Payment::count());
    }

    public function test_the_rest_charge_follows_the_pvit_contract(): void
    {
        $this->fakePvit();

        $this->runConfirmed(750, '077222333')->assertSuccessful();
        $reference = Payment::sole()->reference;

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.pvit.test/v2/PAYCODE/rest'
            && $r->method() === 'POST'
            && $r->header('X-Secret') === [$this->pvitSecret]
            && $r->header('X-Callback-MediaType') === ['application/json']
            && $r['amount'] === 750
            && $r['reference'] === $reference
            && $r['service'] === 'RESTFUL'
            && $r['transaction_type'] === 'PAYMENT'
            && $r['customer_account_number'] === '077222333'
            && $r['operator_code'] === 'AIRTEL_MONEY'
            && $r['callback_url_code'] === 'CALLBACK1'
            && $r['merchant_operation_account_code'] === 'ACC_TEST'
            && $r['owner_charge'] === 'CUSTOMER'
            && $r['owner_charge_operator'] === 'CUSTOMER'
            && is_string($r['agent']) && is_string($r['product']) && is_string($r['free_info']));
    }

    /** PVit answered 422 "Field 'free_info' information must not exceed 15 characters". */
    public function test_the_rest_charge_keeps_free_info_within_pvit_limit(): void
    {
        $this->fakePvit();

        $this->runConfirmed(500)->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest')
            && is_string($r['free_info'])
            && mb_strlen($r['free_info']) <= 15);
    }

    public function test_a_pending_answer_creates_a_pending_payment_tied_to_no_quote_or_folder(): void
    {
        $this->fakePvit('PENDING');

        $this->runConfirmed(500)->expectsOutputToContain('en attente')->assertSuccessful();

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->status);
        $this->assertEquals(500, $payment->amount);
        $this->assertMatchesRegularExpression('/^RS[A-Z0-9]{14}$/', $payment->reference);
        $this->assertNull($payment->quote_id);
        $this->assertNull($payment->folder_id);
    }

    public function test_a_confirmed_charge_is_reported_paid(): void
    {
        $this->fakePvit('SUCCESS', 500);

        $this->runConfirmed(500)->expectsOutputToContain('PAYÉ')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid->value, (int) Payment::sole()->status);
    }

    public function test_a_declined_charge_is_reported_refused(): void
    {
        $this->fakePvit('FAILED', 1500);

        $this->runConfirmed(1500)->expectsOutputToContain('REFUSÉ')->assertSuccessful();

        $this->assertSame(PaymentStatus::Refused->value, (int) Payment::sole()->status);
    }

    public function test_a_rest_error_leaves_no_pending_payment(): void
    {
        $this->fakePvit(overrides: ['rest' => Http::response(['status' => 'FAILED', 'status_code' => '400', 'message' => 'Invalid operator'], 400)]);

        $this->runConfirmed()->assertFailed();

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Cancelled->value, (int) $payment->status);
        $this->assertNotNull($payment->expired_at);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/status'));
    }

    public function test_an_answer_for_another_reference_is_an_error(): void
    {
        $this->fakePvit(overrides: ['rest' => Http::response(['status' => 'PENDING', 'status_code' => '200', 'merchant_reference_id' => 'RSOTHER00000000'])]);

        $this->runConfirmed()->assertFailed();

        $this->assertSame(PaymentStatus::Cancelled->value, (int) Payment::sole()->status);
    }

    public function test_the_phone_number_and_the_holder_name_never_reach_the_logs(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = [$e->message, $e->context];
        });
        $this->fakePvit();

        $this->runConfirmed(500, '074111111')->assertSuccessful();

        $logs = json_encode($logged, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('074111111', $logs);
        $this->assertStringNotContainsString('John Doe', $logs);
        $this->assertStringContainsString('074***111', $logs);
    }

    public function test_nothing_is_charged_when_the_operator_does_not_confirm(): void
    {
        $this->fakePvit();

        $this->runCommand()
            ->expectsConfirmation('Débiter 500 XAF sur 074***111 ?', 'no')
            ->assertFailed();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/rest'));
        $this->assertSame(0, Payment::count());
    }

    /** A timeout may hide a request PVit did process: the payment is not closed, its result is awaited. */
    public function test_a_rest_timeout_keeps_the_payment_pending_and_waits_for_its_result(): void
    {
        $this->fakePvit('PENDING', overrides: ['rest' => fn () => throw new ConnectionException('Operation timed out')]);

        $this->runConfirmed()->expectsOutputToContain('inconnu')->assertSuccessful();

        $this->assertSame(PaymentStatus::Pending->value, (int) Payment::sole()->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/status'));
    }

    public function test_pvit_error_bodies_never_reach_the_logs(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = [$e->message, $e->context];
        });
        $this->fakePvit(overrides: ['rest' => Http::response(['status' => 'FAILED', 'message' => 'Compte de JEAN MBA, +241 74 11 11 11 refusé'], 400)]);

        $this->runConfirmed()->expectsOutputToContain('JEAN MBA')->assertFailed();

        $logs = json_encode($logged, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('JEAN MBA', $logs);
        $this->assertStringNotContainsString('74 11 11 11', $logs);
    }

    public function test_an_unexpected_answer_shape_does_not_crash_the_command(): void
    {
        $this->fakePvit(overrides: ['rest' => fn (Request $r) => Http::response([
            'status' => 'PENDING',
            'status_code' => '200',
            'merchant_reference_id' => $r['reference'],
            'reference_id' => ['PAY1'],
            'message' => ['nested' => 'x'],
        ])]);

        $this->runConfirmed()->assertSuccessful();
    }
}
