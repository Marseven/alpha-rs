<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentStatus;
use App\Enums\SettlementOutcome;
use App\Events\PaymentSettled;
use App\Models\Folder;
use App\Models\Payment;
use App\Models\Quote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code allowed to move a payment out of PENDING.
 *
 * What triggers it (the PSP webhook, the reconciliation command) is never
 * trusted: PVit does not sign its callbacks, so the status and the amount
 * always come from a server-to-server inquiry. Transitions are PENDING -> PAID
 * and PENDING -> REFUSED only; a replay is a no-op, and the row is locked so
 * two concurrent notifications cannot both settle it.
 */
final class PaymentSettlementService
{
    public function __construct(private readonly PaymentProviderInterface $provider)
    {
    }

    /**
     * @param  string|null  $providerTransactionId  PSP transaction id, stored for support only
     */
    public function settle(string $reference, ?string $providerTransactionId = null): SettlementOutcome
    {
        $payment = Payment::where('reference', $reference)->first();

        if (! $payment) {
            Log::warning('Payment settlement: unknown reference', ['reference' => $reference]);

            return SettlementOutcome::UnknownReference;
        }

        if ($outcome = $this->outcomeForNonPending($payment)) {
            return $outcome;
        }

        $result = $this->provider->verify($reference);

        if ($result->isDeclined()) {
            return $this->transition($payment, PaymentStatus::Refused, fn (Payment $locked) => null)
                ? SettlementOutcome::Declined
                : SettlementOutcome::AlreadySettled;
        }

        if (! $result->successful) {
            Log::info('Payment settlement: not confirmed by the provider', [
                'reference' => $reference,
                'provider_status' => $result->status,
            ]);

            return SettlementOutcome::NotConfirmed;
        }

        if (round($result->amount, 2) !== round((float) $payment->amount, 2)) {
            Log::critical('Payment settlement: confirmed amount differs from the expected amount', [
                'reference' => $reference,
                'expected' => (float) $payment->amount,
                'confirmed' => $result->amount,
            ]);

            return SettlementOutcome::AmountMismatch;
        }

        $settled = $this->transition($payment, PaymentStatus::Paid, function (Payment $locked) use ($result, $providerTransactionId) {
            $locked->transaction_id = $providerTransactionId;
            $locked->operator = $result->operator;
            $locked->paid_at = now()->toDateTimeString();
        });

        if (! $settled) {
            return SettlementOutcome::AlreadySettled;
        }

        PaymentSettled::dispatch($payment->refresh());
        Log::info('Payment settled', ['reference' => $reference]);

        return SettlementOutcome::Paid;
    }

    /**
     * Close a payment nobody could confirm in time (PENDING -> CANCELLED).
     * Only the reconciliation calls it, after a last unconfirmed inquiry.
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

    /** Final or unexpected states short-circuit before any outbound call. */
    private function outcomeForNonPending(Payment $payment): ?SettlementOutcome
    {
        $status = (int) $payment->status;

        if (in_array($status, [PaymentStatus::Paid->value, PaymentStatus::Refused->value], true)) {
            return SettlementOutcome::AlreadySettled;
        }

        if ($status !== PaymentStatus::Pending->value) {
            Log::warning('Payment settlement: payment is not pending', [
                'reference' => $payment->reference,
                'status' => $status,
            ]);

            return SettlementOutcome::InvalidState;
        }

        return null;
    }

    /**
     * Move a still-pending payment to $to under a row lock; false when another
     * notification settled it in the meantime.
     *
     * @param  callable(Payment): void  $apply  extra fields to set on the locked row
     */
    private function transition(Payment $payment, PaymentStatus $to, callable $apply): bool
    {
        return DB::transaction(function () use ($payment, $to, $apply) {
            $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->first();

            if (! $locked || (int) $locked->status !== PaymentStatus::Pending->value) {
                return false;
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

    /**
     * The business record (folder or quote) follows its payment. It used to be
     * updated only by the browser return page, so a client who closed the tab
     * was charged while their case stayed unpaid.
     */
    private function markEntityPaid(Payment $payment): void
    {
        $entity = $payment->folder_id
            ? Folder::find($payment->folder_id)
            : ($payment->quote_id ? Quote::find($payment->quote_id) : null);

        if (! $entity) {
            Log::warning('Payment settled without a related folder or quote', ['reference' => $payment->reference]);

            return;
        }

        if ((int) $entity->status !== PaymentStatus::Paid->value) {
            $entity->status = PaymentStatus::Paid->value;
            $entity->save();
        }
    }
}
