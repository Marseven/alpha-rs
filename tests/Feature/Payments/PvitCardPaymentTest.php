<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Exceptions\PvitException;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * Visa / Mastercard goes through the same payment link as mobile money, with
 * PVit's VISA_MASTERCARD service, its own operation account, and the client's
 * phone number, which PVit requires for that service.
 */
class PvitCardPaymentTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    private const CARD = 'VISA_MASTERCARD';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
        config(['services.pvit.accounts.' . self::CARD => 'ACC_CARD']);
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => fn (Request $r) => Http::response([
                'operation_account_code' => $r['operationAccountCode'],
                'secret' => 'key-of-' . $r['operationAccountCode'],
                'expires_in' => 3600,
            ]),
            'api.pvit.test/LINKCODE/link*' => $this->linkResponse(),
        ]);
    }

    private function quoteWithPhone(User $owner, string $phone): Quote
    {
        $quote = $this->makeQuote($owner);
        $quote->phone = $phone;
        $quote->save();

        return $quote;
    }

    /** A card payment started by its owner, still pending. */
    private function startedCardPayment(): Payment
    {
        $owner = $this->makeUser();
        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => self::CARD]);

        return Payment::sole();
    }

    /** PVit's successive answers about the payment. */
    private function fakeStatuses(Payment $payment, string ...$statuses): void
    {
        $sequence = Http::sequence();
        foreach ($statuses as $status) {
            $sequence->push(['status' => $status, 'amount' => 50000, 'operator' => self::CARD, 'merchant_reference_id' => $payment->reference]);
        }
        Http::fake(['api.pvit.test/STATUSCODE/status*' => $sequence]);
    }

    private function notify(Payment $payment, string $status): void
    {
        $this->postJson('/notify/pvit/webhook-token-test', [
            'transactionId' => 'PAYCARD1',
            'merchantReferenceId' => $payment->reference,
            'status' => $status,
            'code' => 200,
        ])->assertOk();
    }

    public function test_a_card_payment_opens_the_card_form_on_the_card_account(): void
    {
        $owner = $this->makeUser();
        $quote = $this->quoteWithPhone($owner, '+241 74 01 02 03');

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => self::CARD])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['service'] === self::CARD
            && $r['customer_account_number'] === '074010203'
            && $r['merchant_operation_account_code'] === 'ACC_CARD'
            && $r->header('X-Secret') === ['key-of-ACC_CARD']);
        $this->assertSame(self::CARD, Payment::sole()->operator);
    }

    public function test_a_folder_can_be_paid_by_card(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/folder/pay/' . $this->makeFolder($owner)->id, ['operator' => self::CARD])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['service'] === self::CARD
            && $r['customer_account_number'] === '074010203');
    }

    /** @return array<string, array{string}> */
    public static function mobileOperators(): array
    {
        return ['Airtel' => ['AIRTEL_MONEY'], 'Moov' => ['MOOV_MONEY']];
    }

    /** The phone number leaves the application only when PVit requires it. */
    #[DataProvider('mobileOperators')]
    public function test_mobile_money_keeps_the_web_checkout_and_sends_no_phone_number(string $operator): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => $operator]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link')
            && $r['service'] === 'WEB'
            && ! array_key_exists('customer_account_number', $r->data()));
    }

    public function test_an_unusable_phone_number_is_explained_and_nothing_is_started(): void
    {
        $owner = $this->makeUser();
        $quote = $this->quoteWithPhone($owner, '1234');
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
            $logs[] = $e->message . json_encode($e->context);
        });

        $this->actingAs($owner)
            ->from('/quote/payment/' . $quote->id)
            ->post('/quote/pay/' . $quote->id, ['operator' => self::CARD])
            ->assertRedirect('/quote/payment/' . $quote->id)
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'numéro de téléphone'));

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
        $this->assertStringNotContainsString('1234', implode("\n", $logs));
    }

    public function test_the_card_is_neither_offered_nor_charged_without_its_account(): void
    {
        config(['services.pvit.accounts.' . self::CARD => null]);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->get('/quote/payment/' . $quote->id)
            ->assertOk()
            ->assertSee('value="AIRTEL_MONEY"', false)
            ->assertDontSee('value="' . self::CARD . '"', false)
            ->assertDontSee('Carte bancaire');
        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => self::CARD])
            ->assertSessionHasErrors('operator');

        Http::assertNothingSent();
    }

    public function test_the_payment_page_offers_the_card_next_to_mobile_money(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)->get('/quote/payment/' . $this->makeQuote($owner)->id)
            ->assertOk()
            ->assertSee('Votre moyen de paiement')
            ->assertSeeInOrder(['Airtel Money', 'Moov Money', 'Carte bancaire', 'Visa, Mastercard']);
    }

    public function test_a_pending_mobile_money_link_is_not_reused_for_the_card(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY']);
        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => self::CARD]);

        $this->assertSame(['AIRTEL_MONEY', self::CARD], Payment::orderBy('id')->pluck('operator')->all());
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), '/link')));
    }

    public function test_a_card_payment_is_confirmed_on_the_card_account(): void
    {
        $payment = $this->startedCardPayment();

        $this->fakeStatuses($payment, 'SUCCESS');
        $this->notify($payment, 'SUCCESS');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/status')
            && $r['accountOperationCode'] === 'ACC_CARD');
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->status);
        $this->assertSame('Carte bancaire', $payment->operatorLabel());
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->quote->status);
    }

    /** First try refused by the bank, second one accepted on the same PVit page: the client was charged. */
    public function test_a_card_refused_then_accepted_ends_up_paid(): void
    {
        $payment = $this->startedCardPayment();

        $this->fakeStatuses($payment, 'FAILED', 'SUCCESS');
        $this->notify($payment, 'FAILED');
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->notify($payment, 'SUCCESS');

        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->quote->status);
    }

    /** The notification alone proves nothing: only the status API credits. */
    public function test_a_refused_card_stays_refused_when_pvit_does_not_confirm(): void
    {
        $payment = $this->startedCardPayment();

        $this->fakeStatuses($payment, 'FAILED', 'FAILED');
        $this->notify($payment, 'FAILED');
        $this->notify($payment, 'SUCCESS');

        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $payment->quote->status);
    }

    /** The client goes back to the quote instead of the return page: no second charge. */
    public function test_paying_again_after_a_refusal_first_checks_the_refused_payment(): void
    {
        $payment = $this->startedCardPayment();
        $this->fakeStatuses($payment, 'FAILED', 'SUCCESS');
        $this->notify($payment, 'FAILED');

        $this->post('/quote/pay/' . $payment->quote_id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect(route('payment.return', ['reference' => $payment->reference]));

        $this->assertSame(PaymentStatus::Paid->value, (int) Payment::sole()->status);
    }

    public function test_paying_again_after_a_real_refusal_opens_a_new_link(): void
    {
        $payment = $this->startedCardPayment();
        $this->fakeStatuses($payment, 'FAILED', 'FAILED');
        $this->notify($payment, 'FAILED');

        $this->post('/quote/pay/' . $payment->quote_id, ['operator' => self::CARD])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        $this->assertSame(2, Payment::count());
    }

    private function assertCardOffered(User $user, bool $offered): void
    {
        $quote = $this->makeQuote($user);
        $this->flushSession(); // another user may be signed in
        $page = $this->actingAs($user)->get('/quote/payment/' . $quote->id)->assertOk()->assertSee('Airtel Money');
        $offered ? $page->assertSee('Carte bancaire') : $page->assertDontSee('Carte bancaire');

        $start = $this->actingAs($user)->post('/quote/pay/' . $quote->id, ['operator' => self::CARD]);
        $offered ? $start->assertRedirect('https://checkout.mypvit.pro/PAY1') : $start->assertSessionHasErrors('operator');
    }

    public function test_the_card_can_be_opened_to_admins_only(): void
    {
        config(['services.pvit.card_access' => 'admin']);

        $this->assertCardOffered($this->makeUser(), false);
        $this->assertCardOffered($this->makeAdmin(), true);
    }

    /** @return array<string, array{string}> */
    public static function closedAccess(): array
    {
        return ['closed' => ['none'], 'a value we do not know' => ['yes']];
    }

    #[DataProvider('closedAccess')]
    public function test_the_card_can_be_closed_to_everyone(string $access): void
    {
        config(['services.pvit.card_access' => $access]);

        $this->assertCardOffered($this->makeUser(), false);
        $this->assertCardOffered($this->makeAdmin(), false);
    }

    /** Security review: closing the card in an emergency must not lose the payments under way. */
    public function test_a_payment_under_way_is_still_confirmed_once_the_card_is_closed(): void
    {
        $payment = $this->startedCardPayment();
        config(['services.pvit.card_access' => 'none']);

        $this->fakeStatuses($payment, 'SUCCESS');
        $this->notify($payment, 'SUCCESS');

        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
    }

    public function test_the_lab_does_not_offer_the_card_without_its_account(): void
    {
        config(['services.pvit.lab' => true, 'services.pvit.accounts.' . self::CARD => null]);

        $this->assertCardOffered($this->makeAdmin(), false);
    }

    /** Security review: cutting the body first left part of the number, and separators hid it. */
    public function test_a_phone_number_in_a_pvit_error_is_masked_whatever_its_form(): void
    {
        $spaced = PvitException::gateway('link', 422, '{"message":"Numéro +241 74 01-02.03 refusé"}')->getMessage();
        $cut = PvitException::gateway('link', 422, str_repeat('x', 296) . '074010203')->getMessage();

        $this->assertStringNotContainsString('74 01', $spaced);
        $this->assertStringContainsString('refusé', $spaced);
        $this->assertStringNotContainsString('0740', $cut);
        $this->assertLessThan(360, strlen($cut));
    }
}
