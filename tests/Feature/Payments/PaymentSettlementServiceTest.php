<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Enums\SettlementOutcome;
use App\Mail\QuoteAdminMessage;
use App\Mail\QuoteMessage;
use App\Models\Payment;
use App\Repositories\PaymentRepository;
use App\Services\Payments\PaymentProviderInterface;
use App\Services\Payments\PaymentSettlementService;
use App\Services\Payments\PaymentVerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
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
        return new PaymentSettlementService($this->provider, new PaymentRepository());
    }

    private function pendingQuotePayment(string $reference, string $amount = '100'): Payment
    {
        $quote = $this->makeQuote($this->makeUser());

        return $this->makePayment(['reference' => $reference, 'quote_id' => $quote->id, 'amount' => $amount]);
    }

    private function refusedQuotePayment(string $reference): Payment
    {
        $payment = $this->pendingQuotePayment($reference);
        $payment->status = PaymentStatus::Refused->value;
        $payment->operator = 'AIRTEL_MONEY';
        $payment->save();

        return $payment;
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

    public function test_unavailable_provider_is_told_apart_from_an_unconfirmed_payment(): void
    {
        $payment = $this->pendingQuotePayment('RSDOWN');
        $this->provider->result = PaymentVerificationResult::unavailable('RSDOWN');

        $this->assertSame(SettlementOutcome::ProviderUnavailable, $this->service()->settle('RSDOWN'));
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

    /**
     * A client may try again on the same PVit page after a refusal: the money
     * is taken by the second attempt, so the refusal is not final.
     */
    public function test_refused_payment_confirmed_later_is_paid(): void
    {
        $payment = $this->refusedQuotePayment('RSRETRIED');
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSRETRIED');

        $this->assertSame(SettlementOutcome::Paid, $this->service()->settle('RSRETRIED'));
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->quote()->first()->status);
    }

    /** @return array<string, array{PaymentVerificationResult, SettlementOutcome}> */
    public static function answersThatConfirmNothing(): array
    {
        return [
            'declined again' => [PaymentVerificationResult::declined('RSREFUSED'), SettlementOutcome::AlreadySettled],
            'still pending' => [PaymentVerificationResult::failed('pending', 'RSREFUSED'), SettlementOutcome::NotConfirmed],
            'PVit unreachable' => [PaymentVerificationResult::unavailable('RSREFUSED'), SettlementOutcome::ProviderUnavailable],
            'another amount' => [PaymentVerificationResult::paid(99, 'RSREFUSED'), SettlementOutcome::AmountMismatch],
        ];
    }

    #[DataProvider('answersThatConfirmNothing')]
    public function test_refused_payment_stays_refused_without_a_confirmation(PaymentVerificationResult $answer, SettlementOutcome $expected): void
    {
        $payment = $this->refusedQuotePayment('RSREFUSED');
        $this->provider->result = $answer;

        $this->assertSame($expected, $this->service()->settle('RSREFUSED'));
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusalsTooUncertainToReopen(): array
    {
        return [
            'opened more than a week ago' => [['created_at' => '-8 days']],
            'no operator (older than the operator choice)' => [['operator' => null]],
            'unknown operator' => [['operator' => 'EBILLING']],
        ];
    }

    /** Security review: an old refusal must not be reopened, whatever PVit would answer. */
    #[DataProvider('refusalsTooUncertainToReopen')]
    public function test_an_old_or_unattributed_refusal_is_final(array $attributes): void
    {
        $payment = $this->refusedQuotePayment('RSOLDREFUSAL');
        if (isset($attributes['created_at'])) {
            $attributes['created_at'] = now()->modify($attributes['created_at']);
        }
        $payment->forceFill($attributes)->save();
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSOLDREFUSAL');

        $this->service()->settle('RSOLDREFUSAL');

        $this->assertSame(0, $this->provider->calls);
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
    }

    public function test_refused_payment_never_expires(): void
    {
        $payment = $this->refusedQuotePayment('RSREFUSED');

        $this->assertFalse($this->service()->expire($payment));
        $this->assertSame(PaymentStatus::Refused->value, (int) $payment->refresh()->status);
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

    /** Security review: a client who pays after our 24 h expiry is still credited. */
    public function test_expired_payment_confirmed_later_is_paid(): void
    {
        $payment = $this->pendingQuotePayment('RSLATEPAY');
        $this->assertTrue($this->service()->expire($payment));
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSLATEPAY');

        $this->assertSame(SettlementOutcome::Paid, $this->service()->settle('RSLATEPAY'));
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid->value, (int) $payment->quote()->first()->status);
    }

    public function test_expired_payment_declined_later_stays_cancelled(): void
    {
        $payment = $this->pendingQuotePayment('RSLATENO');
        $this->service()->expire($payment);
        $this->provider->result = PaymentVerificationResult::declined('RSLATENO');

        $this->assertSame(SettlementOutcome::AlreadySettled, $this->service()->settle('RSLATENO'));
        $this->assertSame(PaymentStatus::Cancelled->value, (int) $payment->refresh()->status);
    }

    /** Security review: a payment never moves a processed quote back to paid. */
    public function test_settlement_does_not_regress_a_processed_quote(): void
    {
        $payment = $this->pendingQuotePayment('RSPROCESSED');
        $quote = $payment->quote()->first();
        $quote->status = 6; // STATUT_DO
        $quote->save();
        $this->provider->result = PaymentVerificationResult::paid(100, 'RSPROCESSED');

        $this->assertSame(SettlementOutcome::Paid, $this->service()->settle('RSPROCESSED'));
        $this->assertSame(6, (int) $quote->refresh()->status);
    }
}
