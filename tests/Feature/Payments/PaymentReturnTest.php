<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * The page the PSP sends the client back to only DISPLAYS the payment state.
 * The webhook (confirmed by a status inquiry) is the only writer.
 *
 * Audit 2026-12-15, C3: /callback-singpay/{type}/{entity}/{reference} loaded
 * the payment from the URL reference with no link to the entity, then marked
 * the entity PAID. Replaying another client's paid reference against one's own
 * quote marked it paid for free.
 */
class PaymentReturnTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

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

    public function test_return_page_never_changes_a_pending_payment(): void
    {
        [$owner, $quote, $payment] = $this->quoteWithPayment('RSPENDING', PaymentStatus::Pending);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSPENDING')
            ->assertOk()
            ->assertSee('en cours de confirmation');

        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $quote->refresh()->status);
    }

    public function test_return_page_shows_a_confirmed_payment(): void
    {
        [$owner] = $this->quoteWithPayment('RSCONFIRMED', PaymentStatus::Paid);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSCONFIRMED')
            ->assertOk()
            ->assertSee('Paiement confirmé');
    }

    public function test_return_page_shows_a_declined_payment(): void
    {
        [$owner] = $this->quoteWithPayment('RSDECLINED', PaymentStatus::Refused);

        $this->actingAs($owner)
            ->get('/paiement/retour?reference=RSDECLINED')
            ->assertOk()
            ->assertSee('Paiement non abouti');
    }

    public function test_without_reference_the_clients_latest_payment_is_shown(): void
    {
        // PVit redirects to a fixed URL, without our reference.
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
