<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SettlementOutcome;
use App\Events\PaymentSettled;
use App\Models\Payment;
use App\Repositories\PaymentRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code allowed to move a payment out of PENDING.
 *
 * What triggers it (the PSP webhook, the reconciliation command) is never
 * trusted: PVit does not sign its callbacks, so the status and the amount
 * always come from a server-to-server inquiry. Transitions are PENDING -> PAID
 * and PENDING -> REFUSED, plus EXPIRED or REFUSED -> PAID when PVit confirms a
 * payment made after our expiry or a first refusal; a replay on a paid payment
 * is a no-op, and the row is locked so two concurrent notifications cannot
 * both settle it.
 */
final class PaymentSettlementService
{
    /**
     * Folder/quote statuses a payment must never overwrite: STATUT_PAID (5)
     * and STATUT_DO (6, processed). Literal values: the STATUT_* define()s are
     * only loaded with the HTTP controllers, not in the console.
     */
    public const SETTLED_ENTITY_STATUSES = [5, 6];

    /** Past this age, a refusal is final: no PVit page stays open that long. */
    private const REFUSAL_FINAL_AFTER_DAYS = 7;

    public function __construct(
        private readonly PaymentProviderInterface $provider,
        private readonly PaymentRepository $payments,
    ) {
    }

    /**
     * @param  string|null  $providerTransactionId  PSP transaction id, stored for support only
     */
    public function settle(string $reference, ?string $providerTransactionId = null): SettlementOutcome
    {
        $payment = $this->payments->findByReference($reference);

        if (! $payment) {
            Log::warning('Payment settlement: unknown reference', ['reference' => $reference]);

            return SettlementOutcome::UnknownReference;
        }

        if ($outcome = $this->outcomeForNonPending($payment)) {
            return $outcome;
        }

        $result = $this->provider->verify($reference, PaymentMethod::tryFrom((string) $payment->operator));

        return match (true) {
            $result->successful => $this->settleAsPaid($payment, $result, $providerTransactionId),
            $result->isDeclined() => $this->decline($payment),
            default => $this->unresolved($payment, $result),
        };
    }

    /**
     * Close a payment nobody could confirm in time (PENDING -> CANCELLED):
     * payments:reconcile after a last unconfirmed inquiry, or
     * pvit:sandbox-payment when PVit refused the REST request.
     */
    public function expire(Payment $payment): bool
    {
        $expired = $this->transition($payment, PaymentStatus::Cancelled, function (Payment $locked) {
            $locked->expired_at = now()->toDateTimeString();
        });

        if ($expired) {
            Log::info('Payment expired without confirmation', ['reference' => $payment->reference]);
        }

        return $expired;
    }

    private function settleAsPaid(Payment $payment, PaymentVerificationResult $result, ?string $providerTransactionId): SettlementOutcome
    {
        if (! $this->amountMatches($payment, $result)) {
            return SettlementOutcome::AmountMismatch;
        }

        $settled = $this->transition($payment, PaymentStatus::Paid, function (Payment $locked) use ($result, $providerTransactionId) {
            $locked->transaction_id = $providerTransactionId;
            $locked->operator = $this->operatorOf($locked, $result);
            $locked->paid_at = now()->toDateTimeString();
        });

        if (! $settled) {
            return SettlementOutcome::AlreadySettled;
        }

        PaymentSettled::dispatch($payment->refresh());
        Log::info('Payment settled', ['reference' => $payment->reference]);

        return SettlementOutcome::Paid;
    }

    /** The chosen operator tells which account holds the money: PVit's answer never replaces it. */
    private function operatorOf(Payment $payment, PaymentVerificationResult $result): ?string
    {
        if ($payment->operator !== null && $result->operator !== null && $payment->operator !== $result->operator) {
            Log::warning('Payment settled by another operator than the chosen one', [
                'reference' => $payment->reference,
                'chosen' => $payment->operator,
                'confirmed' => $result->operator,
            ]);
        }

        return $payment->operator ?? $result->operator;
    }

    private function amountMatches(Payment $payment, PaymentVerificationResult $result): bool
    {
        if (round($result->amount, 2) === round((float) $payment->amount, 2)) {
            return true;
        }

        Log::critical('Payment settlement: confirmed amount differs from the expected amount', [
            'reference' => $payment->reference,
            'expected' => (float) $payment->amount,
            'confirmed' => $result->amount,
        ]);

        return false;
    }

    private function decline(Payment $payment): SettlementOutcome
    {
        return $this->transition($payment, PaymentStatus::Refused, fn (Payment $locked) => null)
            ? SettlementOutcome::Declined
            : SettlementOutcome::AlreadySettled;
    }

    /** Still pending at PVit, or PVit could not be asked: the payment stays as it is. */
    private function unresolved(Payment $payment, PaymentVerificationResult $result): SettlementOutcome
    {
        Log::info('Payment settlement: not confirmed by the provider', [
            'reference' => $payment->reference,
            'provider_status' => $result->status,
        ]);

        return $result->isUnavailable()
            ? SettlementOutcome::ProviderUnavailable
            : SettlementOutcome::NotConfirmed;
    }

    /** Final or unexpected states short-circuit before any outbound call. */
    private function outcomeForNonPending(Payment $payment): ?SettlementOutcome
    {
        $status = (int) $payment->status;

        if ($status === PaymentStatus::Paid->value) {
            return SettlementOutcome::AlreadySettled;
        }

        if ($status === PaymentStatus::Pending->value || $this->mayStillBePaid($payment)) {
            return null;
        }

        Log::warning('Payment settlement: payment is not pending', [
            'reference' => $payment->reference,
            'status' => $status,
        ]);

        return SettlementOutcome::InvalidState;
    }

    /**
     * Move a payment to $to under a row lock; false when another notification
     * settled it in the meantime.
     *
     * @param  callable(Payment): void  $apply  extra fields to set on the locked row
     */
    private function transition(Payment $payment, PaymentStatus $to, callable $apply): bool
    {
        return DB::transaction(function () use ($payment, $to, $apply) {
            $locked = $this->payments->lockForUpdate($payment);

            if (! $locked || ! $this->canMove($locked, $to)) {
                return false;
            }

            if ($this->mayStillBePaid($locked)) {
                Log::warning('Payment confirmed after its expiry or refusal', ['reference' => $locked->reference]);
            }

            $apply($locked);
            $locked->status = $to->value;
            $locked->save();

            if ($to === PaymentStatus::Paid) {
                $this->markEntityPaid($locked);
            }

            return true;
        });
    }

    /** PENDING moves anywhere; a refused or expired payment can only be paid. */
    private function canMove(Payment $payment, PaymentStatus $to): bool
    {
        return (int) $payment->status === PaymentStatus::Pending->value
            || ($to === PaymentStatus::Paid && $this->mayStillBePaid($payment));
    }

    /**
     * Closed on our side while PVit's page may still be open: the client can
     * pay a link we gave up on, or succeed there after a first refusal. An old
     * refusal, or one whose account is unknown, is never reopened.
     */
    public function mayStillBePaid(Payment $payment): bool
    {
        if ($this->isExpired($payment)) {
            return true;
        }

        return (int) $payment->status === PaymentStatus::Refused->value
            && PaymentMethod::tryFrom((string) $payment->operator) !== null
            && (bool) $payment->created_at?->gt(now()->subDays(self::REFUSAL_FINAL_AFTER_DAYS));
    }

    /** Cancelled by payments:reconcile (legacy cancellations have no expiry date). */
    private function isExpired(Payment $payment): bool
    {
        return (int) $payment->status === PaymentStatus::Cancelled->value && $payment->expired_at !== null;
    }

    /**
     * The business record (folder or quote) follows its payment. It used to be
     * updated only by the browser return page, so a client who closed the tab
     * was charged while their case stayed unpaid.
     */
    private function markEntityPaid(Payment $payment): void
    {
        $entity = $this->payments->lockEntityOf($payment);

        if (! $entity) {
            Log::warning('Payment settled without a related folder or quote', ['reference' => $payment->reference]);

            return;
        }

        if (in_array((int) $entity->status, self::SETTLED_ENTITY_STATUSES, true)) {
            // Already paid or processed: never regress it; a second payment
            // for the same record needs a human look (refund).
            Log::critical('Payment settled for a record already paid or processed', [
                'reference' => $payment->reference,
                'entity_status' => (int) $entity->status,
            ]);

            return;
        }

        $entity->status = PaymentStatus::Paid->value;
        $entity->save();
    }
}
