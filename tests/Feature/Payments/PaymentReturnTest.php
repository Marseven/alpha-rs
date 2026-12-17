<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\User;
use App\Services\Payments\PaymentProviderInterface;
use App\Services\Payments\PaymentVerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * The page the client lands on after paying. Its outcome comes from our own
 * records and, for a payment still pending, from a server-to-server status
 * inquiry settled by PaymentSettlementService (same rules as the webhook).
 * Nothing in the URL decides the outcome: PVit cannot redirect to distinct
 * success and failure URLs (production, 2026-12-17).
 *
 * Audit 2026-12-15, C3: /callback-singpay/{type}/{entity}/{reference} loaded
 * the payment from the URL reference with no link to the entity, then marked
 * the entity PAID. Replaying another client's paid reference against one's own
 * quote marked it paid for free.
 */
class PaymentReturnTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    private FakePaymentProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentProvider(); // default: not confirmed yet
        $this->app->instance(PaymentProviderInterface::class, $this->provider);
    }

    /** @return array{0: User, 1: Quote, 2: Payment} */
    private function quoteWithPayment(string $reference, PaymentStatus $status): array
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $payment = $this->makePayment([
            'reference' => $reference,
            'quote_id' => $quote->id,
            'customer_id' => $owner->id,
            'amount' => '50000',
            'status' => $status->value,
        ]);

        return [$owner, $quote, $payment];
    }

    public function test_c3_replaying_another_clients_paid_reference_marks_nothing_paid(): void
    {
        [, $victimQuote, $victimPayment] = $this->quoteWithPayment('RSVICTIMPAID', PaymentStatus::Paid);
        [$attacker, $attackerQuote, $attackerPayment] = $this->quoteWithPayment('RSATTACKER', PaymentStatus::Pending);

        // The original attack: own quote id + someone else's paid reference.
        $this->actingAs($attacker)
            ->get('/callback-singpay/quote/' . $attackerQuote->id . '/RSVICTIMPAID')
            ->assertNotFound();
        // Same replay against the new return page.
        $this->actingAs($attacker)
            ->get('/paiement/retour?reference=RSVICTIMPAID')
            ->assertNotFound();

        $this->assertNotSame(PaymentStatus::Paid->value, (int) $attackerQuote->refresh()->status);
        $this->assertSame(PaymentStatus::Pending->value, (int) $attackerPayment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $victimPayment->refresh()->status);
        $this->assertSame((int) $victimQuote->status, (int) $victimQuote->refresh()->status);
    }

    public function test_pending_payment_confirmed_by_pvit_is_shown_paid(): void
    {
        [$owner, $quote, $payment] = $this->quoteWithPayment('RSCONFIRMNOW', PaymentStatus::Pending);
        $this->provider->result = PaymentVerificationResult::paid(50000, 'RSCONFIRMNOW', 'XAF', 'AIRTEL_MONEY');

        $this->actingAs($owner)
            ->get('/paiement/retour')
            ->assertOk()
            ->assertSee('Paiement confirmé');

        $this->assertSame(1, $this->provider->calls);
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_pending_payment_declined_by_pvit_is_shown_declined_whatever_the_url_says(): void
    {
        [$owner, $quote, $payment] = $this->quoteWithPayment('RSDECLINENOW', PaymentStatus::Pending);
        $this->provider->result = PaymentVerificationResult::declined('RSDECLINENOW');

        $this->actingAs($owner)
            ->get('/paiement/retour?issue=succes')
            ->assertOk()
            ->assertSee('Paiement non abouti')
            ->assertDontSee('Paiement confirmé');

        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_pending_payment_not_yet_confirmed_stays_pending(): void
    {
        [$owner, $quote, $payment] = $this->quoteWithPayment('RSPENDING', PaymentStatus::Pending);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSPENDING')
            ->assertOk()
            ->assertSee('en cours de confirmation');

        $this->assertSame(1, $this->provider->calls);
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_a_confirmed_amount_that_differs_is_not_shown_paid(): void
    {
        [$owner, $quote, $payment] = $this->quoteWithPayment('RSWRONGAMOUNT', PaymentStatus::Pending);
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSWRONGAMOUNT');

        $this->actingAs($owner)
            ->get('/paiement/retour')
            ->assertOk()
            ->assertSee('en cours de confirmation');

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_return_page_shows_a_confirmed_payment_without_asking_pvit(): void
    {
        [$owner] = $this->quoteWithPayment('RSCONFIRMED', PaymentStatus::Paid);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSCONFIRMED')
            ->assertOk()
            ->assertSee('Paiement confirmé');

        $this->assertSame(0, $this->provider->calls);
    }

    /** @return array<string, array{PaymentStatus}> */
    public static function unsuccessfulStatuses(): array
    {
        return ['refused' => [PaymentStatus::Refused], 'expired' => [PaymentStatus::Cancelled]];
    }

    #[DataProvider('unsuccessfulStatuses')]
    public function test_return_page_shows_an_unsuccessful_payment(PaymentStatus $status): void
    {
        [$owner] = $this->quoteWithPayment('RSDECLINED', $status);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSDECLINED')
            ->assertOk()
            ->assertSee('Paiement non abouti');

        $this->assertSame(0, $this->provider->calls);
    }

    public function test_without_reference_the_clients_latest_payment_is_shown(): void
    {
        // PVit sends the client back without our reference.
        [$owner, $quote] = $this->quoteWithPayment('RSOLDER', PaymentStatus::Refused);
        $this->makePayment([
            'reference' => 'RSLATEST',
            'quote_id' => $quote->id,
            'customer_id' => $owner->id,
            'status' => PaymentStatus::Pending->value,
        ]);

        $this->actingAs($owner)
            ->get('/paiement/retour')
            ->assertOk()
            ->assertSee('en cours de confirmation');
    }

    public function test_another_clients_payment_is_neither_shown_nor_checked(): void
    {
        [, , $victimPayment] = $this->quoteWithPayment('RSVICTIM', PaymentStatus::Pending);
        $this->provider->result = PaymentVerificationResult::paid(50000, 'RSVICTIM');
        $stranger = $this->makeUser();

        $this->actingAs($stranger)->get('/paiement/retour')->assertRedirect(route('profil'));
        $this->actingAs($stranger)->get('/paiement/retour?reference=RSVICTIM')->assertNotFound();

        $this->assertSame(0, $this->provider->calls);
        $this->assertSame(PaymentStatus::Pending->value, (int) $victimPayment->refresh()->status);
    }

    public function test_folder_payment_is_shown_with_its_folder(): void
    {
        $owner = $this->makeUser();
        $folder = $this->makeFolder($owner);
        $this->makePayment([
            'reference' => 'RSFOLDER',
            'folder_id' => $folder->id,
            'customer_id' => $owner->id,
            'status' => PaymentStatus::Paid->value,
        ]);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSFOLDER')
            ->assertOk()
            ->assertSee($folder->reference);
    }

    public function test_status_checks_from_the_return_page_are_throttled(): void
    {
        [$owner] = $this->quoteWithPayment('RSTHROTTLE', PaymentStatus::Pending);

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($owner)->get('/paiement/retour')->assertOk();
        }

        $this->actingAs($owner)->get('/paiement/retour')->assertStatus(429);
        $this->assertSame(20, $this->provider->calls);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/paiement/retour')->assertRedirect('/login');
    }

    public function test_client_without_payment_is_sent_back_to_the_profile(): void
    {
        $this->actingAs($this->makeUser())
            ->get('/paiement/retour')
            ->assertRedirect(route('profil'));
    }
}
