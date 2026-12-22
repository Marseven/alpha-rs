<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Exceptions\PvitException;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * In production PVit ties an operation account to a single operator, and issues
 * one secret key per account: the operator the client picks decides which
 * account is charged, and which one is asked about that payment later.
 */
class PvitOperatorAccountsTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => fn (Request $r) => Http::response([
                'operation_account_code' => $r['operationAccountCode'],
                'secret' => 'key-of-' . $r['operationAccountCode'],
                'expires_in' => 3600,
            ]),
            'api.pvit.test/LINKCODE/link*' => $this->linkResponse(),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function operators(): array
    {
        return ['Airtel' => ['AIRTEL_MONEY', 'ACC_AIRTEL'], 'Moov' => ['MOOV_MONEY', 'ACC_MOOV']];
    }

    #[DataProvider('operators')]
    public function test_the_chosen_operator_is_charged_on_its_own_account(string $operator, string $account): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => $operator])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['merchant_operation_account_code'] === $account
            && $r->header('X-Secret') === ['key-of-' . $account]);
        $this->assertSame($operator, Payment::sole()->operator);
    }

    #[DataProvider('operators')]
    public function test_a_folder_is_charged_on_the_account_of_the_chosen_operator(string $operator, string $account): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/folder/pay/' . $this->makeFolder($owner)->id, ['operator' => $operator])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['merchant_operation_account_code'] === $account);
    }

    public function test_each_account_keeps_its_own_secret_key(): void
    {
        $owner = $this->makeUser();

        foreach (['AIRTEL_MONEY', 'MOOV_MONEY', 'AIRTEL_MONEY'] as $operator) {
            $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => $operator]);
        }

        $keys = Http::recorded(fn (Request $r) => str_contains($r->url(), '/link'))
            ->map(fn (array $call) => $call[0]->header('X-Secret')[0])->values()->all();
        $this->assertSame(['key-of-ACC_AIRTEL', 'key-of-ACC_MOOV', 'key-of-ACC_AIRTEL'], $keys);
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), '/renew-secret')), 'One renewal per account.');
    }

    #[DataProvider('operators')]
    public function test_a_payment_is_confirmed_on_the_account_that_was_charged(string $operator, string $account): void
    {
        $owner = $this->makeUser();
        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => $operator]);
        $payment = Payment::sole();
        Http::fake(['api.pvit.test/STATUSCODE/status*' => Http::response([
            'status' => 'SUCCESS',
            'amount' => 50000,
            'merchant_reference_id' => $payment->reference,
        ])]);

        $this->postJson('/notify/pvit/webhook-token-test', [
            'transactionId' => 'PAY1',
            'merchantReferenceId' => $payment->reference,
            'status' => 'SUCCESS',
            'code' => 200,
        ])->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/status')
            && $r['accountOperationCode'] === $account
            && $r->header('X-Secret') === ['key-of-' . $account]);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->status);
        $this->assertSame($operator, $payment->operator, 'Kept when PVit does not repeat the operator.');
    }

    /** The pending Airtel link charges the Airtel account: it cannot serve a Moov payment. */
    public function test_switching_operator_opens_a_new_link(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY']);
        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'MOOV_MONEY']);

        $accounts = Http::recorded(fn (Request $r) => str_contains($r->url(), '/link'))
            ->map(fn (array $call) => $call[0]['merchant_operation_account_code'])->values()->all();
        $this->assertSame(['ACC_AIRTEL', 'ACC_MOOV'], $accounts);
        $this->assertSame(['AIRTEL_MONEY', 'MOOV_MONEY'], Payment::orderBy('id')->pluck('operator')->all());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidOperators(): array
    {
        return [
            'missing' => [null],
            'unknown' => ['ORANGE_MONEY'],
            'an account code' => ['ACC_MOOV'],
            'array' => [['AIRTEL_MONEY']],
        ];
    }

    #[DataProvider('invalidOperators')]
    public function test_a_payment_needs_a_known_operator(mixed $operator): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => $operator])
            ->assertSessionHasErrors('operator');

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    /** Falling back on another account would credit the wrong one: refuse instead. */
    public function test_an_operator_without_account_is_neither_offered_nor_charged(): void
    {
        config(['services.pvit.accounts.MOOV_MONEY' => null]);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->get('/quote/payment/' . $quote->id)
            ->assertOk()
            ->assertSee('value="AIRTEL_MONEY"', false)
            ->assertDontSee('value="MOOV_MONEY"', false);
        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'MOOV_MONEY'])
            ->assertSessionHasErrors('operator');

        Http::assertNothingSent();
    }

    public function test_the_payment_page_offers_both_operators(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)->get('/quote/payment/' . $this->makeQuote($owner)->id)
            ->assertOk()
            ->assertSee('value="AIRTEL_MONEY"', false)->assertSee('Airtel Money')
            ->assertSee('value="MOOV_MONEY"', false)->assertSee('Moov Money');
    }

    public function test_the_payment_page_says_so_when_no_account_is_configured(): void
    {
        config(['services.pvit.accounts' => []]);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->get('/quote/payment/' . $quote->id)
            ->assertOk()
            ->assertSee('momentanément indisponible')
            ->assertDontSee('quote/pay/' . $quote->id);
    }

    /**
     * Security review: a payment without operator was started on the lab
     * account. Once live, confirming it there would credit a real quote with a
     * simulated success.
     */
    public function test_a_payment_without_operator_is_never_confirmed_once_live(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $payment = $this->makePayment(['reference' => 'RSOLDLAB', 'quote_id' => $quote->id, 'customer_id' => $owner->id, 'amount' => '50000']);
        $payment->created_at = now()->subMinutes(10); // past the webhook's grace period
        $payment->save();

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->postJson('/notify/pvit/webhook-token-test', [
            'transactionId' => 'PAY1', 'merchantReferenceId' => 'RSOLDLAB', 'status' => 'SUCCESS', 'code' => 200,
        ])->assertOk();

        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertSame(0, (int) $quote->refresh()->status);
    }

    /** Security review: the chosen operator tells which account holds the money. */
    public function test_another_operator_answered_by_pvit_does_not_replace_the_chosen_one(): void
    {
        $owner = $this->makeUser();
        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'MOOV_MONEY']);
        $payment = Payment::sole();
        Http::fake(['api.pvit.test/STATUSCODE/status*' => $this->statusResponse('SUCCESS', 50000, $payment->reference)]); // AIRTEL_MONEY
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$warnings) {
            $warnings[] = $e->message;
        });

        $this->postJson('/notify/pvit/webhook-token-test', [
            'transactionId' => 'PAY1', 'merchantReferenceId' => $payment->reference, 'status' => 'SUCCESS', 'code' => 200,
        ])->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->status);
        $this->assertSame('MOOV_MONEY', $payment->operator);
        $this->assertContains('Payment settled by another operator than the chosen one', $warnings);
    }

    /** Security review: PVit error bodies may echo our account code. */
    public function test_an_account_code_in_a_pvit_error_is_masked(): void
    {
        $message = PvitException::gateway('link', 422, '{"message":"Account ACC_6a1B2c is not active"}')->getMessage();

        $this->assertStringNotContainsString('6a1B2c', $message);
        $this->assertStringContainsString('is not active', $message);
    }

    /** The lab has a single test account; the live ones must not be touched by a test. */
    #[DataProvider('operators')]
    public function test_lab_mode_charges_the_lab_account_whatever_the_operator(string $operator): void
    {
        config(['services.pvit.lab' => true]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post('/quote/pay/' . $this->makeQuote($admin)->id, ['operator' => $operator])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['merchant_operation_account_code'] === 'ACC_TEST');
        $this->assertSame($operator, Payment::sole()->operator);
    }
}
