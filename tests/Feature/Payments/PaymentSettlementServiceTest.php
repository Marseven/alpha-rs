<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Enums\SettlementOutcome;
use App\Mail\QuoteAdminMessage;
use App\Mail\QuoteMessage;
use App\Models\Payment;
use App\Services\Payments\PaymentProviderInterface;
use App\Services\Payments\PaymentSettlementService;
use App\Services\Payments\PaymentVerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * The settlement service is the only code allowed to move a payment out of
 * PENDING, and only on a server-to-server confirmation by the provider.
 */
class PaymentSettlementServiceTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    private FakePaymentProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentProvider();
    }

    private function service(): PaymentSettlementService
    {
        return new PaymentSettlementService($this->provider);
    }

    private function pendingQuotePayment(string $reference, string $amount = '100'): Payment
    {
        $quote = $this->makeQuote($this->makeUser());

        return $this->makePayment(['reference' => $reference, 'quote_id' => $quote->id, 'amount' => $amount]);
    }

    public function test_payment_statuses_mirror_the_legacy_constants(): void
    {
        class_exists(\App\Http\Controllers\Controller::class); // loads the define()s

        $this->assertSame(STATUT_PENDING, PaymentStatus::Pending->value);
        $this->assertSame(STATUT_REFUSED, PaymentStatus::Refused->value);
        $this->assertSame(STATUT_CANCEL, PaymentStatus::Cancelled->value);
        $this->assertSame(STATUT_PAID, PaymentStatus::Paid->value);
    }

    public function test_confirmed_payment_and_its_quote_are_marked_paid(): void
    {
        $payment = $this->pendingQuotePayment('RSQUOTEPAID');
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSQUOTEPAID', 'XAF', 'AIRTEL_MONEY');

        $outcome = $this->service()->settle('RSQUOTEPAID', 'PAY123');

        $this->assertSame(SettlementOutcome::Paid, $outcome);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->status);
        $this->assertSame('PAY123', $payment->transaction_id);
        $this->assertSame('AIRTEL_MONEY', $payment->operator);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->quote()->first()->status);
    }

    public function test_confirmed_payment_marks_its_folder_paid(): void
    {
        $folder = $this->makeFolder($this->makeUser());
        $this->makePayment(['reference' => 'RSFOLDERPAID', 'folder_id' => $folder->id, 'amount' => '100']);
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSFOLDERPAID');

        $this->service()->settle('RSFOLDERPAID');

        $this->assertSame(PaymentStatus::Paid->value, (int) $folder->refresh()->status);
    }

    public function test_quote_payment_notifies_client_and_admin_once_even_when_replayed(): void
    {
        Mail::fake();
        $this->pendingQuotePayment('RSREPLAY');
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSREPLAY');

        $this->assertSame(SettlementOutcome::Paid, $this->service()->settle('RSREPLAY'));
        $this->assertSame(SettlementOutcome::AlreadySettled, $this->service()->settle('RSREPLAY'));

        Mail::assertQueued(QuoteMessage::class, 1);
        Mail::assertQueued(QuoteAdminMessage::class, 1);
        $this->assertSame(1, $this->provider->calls, 'A settled payment must not be re-inquired.');
    }

    public function test_unknown_reference_is_reported_without_calling_the_provider(): void
    {
        $this->assertSame(SettlementOutcome::UnknownReference, $this->service()->settle('RSNOPE'));
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_unconfirmed_payment_stays_pending(): void
    {
        $payment = $this->pendingQuotePayment('RSAMBIGUOUS');
        $this->provider->result = PaymentVerificationResult::failed('ambiguous', 'RSAMBIGUOUS');

        $this->assertSame(SettlementOutcome::NotConfirmed, $this->service()->settle('RSAMBIGUOUS'));
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_declined_payment_is_refused_and_its_quote_untouched(): void
    {
        $payment = $this->pendingQuotePayment('RSDECLINED');
        $this->provider->result = PaymentVerificationResult::declined('RSDECLINED');

        $this->assertSame(SettlementOutcome::Declined, $this->service()->settle('RSDECLINED'));
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->assertNotSame(PaymentStatus::Paid->value, (int) $payment->quote()->first()->status);
    }

    public function test_confirmed_amount_different_from_the_expected_one_is_rejected(): void
    {
        $payment = $this->pendingQuotePayment('RSAMOUNT', '50000');
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSAMOUNT');

        $this->assertSame(SettlementOutcome::AmountMismatch, $this->service()->settle('RSAMOUNT'));
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->refresh()->status);
    }

    public function test_refused_payment_is_final(): void
    {
        $payment = $this->pendingQuotePayment('RSFINAL');
        $payment->status = PaymentStatus::Refused->value;
        $payment->save();
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSFINAL');

        $this->assertSame(SettlementOutcome::AlreadySettled, $this->service()->settle('RSFINAL'));
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_payment_in_another_state_is_not_settled(): void
    {
        $payment = $this->pendingQuotePayment('RSCANCEL');
        $payment->status = 4; // STATUT_CANCEL
        $payment->save();
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSCANCEL');

        $this->assertSame(SettlementOutcome::InvalidState, $this->service()->settle('RSCANCEL'));
        $this->assertSame(4, (int) $payment->refresh()->status);
    }
}
