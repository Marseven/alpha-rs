<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Folder;
use App\Models\Payment;
use App\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Data access for payments; customer-facing reads are scoped to their owner. */
final class PaymentRepository
{
    /**
     * A customer's payment by reference, or their latest one when no reference
     * is given (the PSP sends the client back to a fixed URL). Another
     * customer's reference is never resolved: that was the C3 replay.
     */
    public function findForCustomer(int $customerId, ?string $reference): ?Payment
    {
        return Payment::query()
            ->with(['folder', 'quote'])
            ->where('customer_id', $customerId)
            ->when($reference !== null, fn ($query) => $query->where('reference', $reference))
            ->latest('id')
            ->first();
    }

    /**
     * The PENDING payment already opened for this entity at this amount with
     * this operator, if any: a link credits the account of one operator only.
     */
    public function latestPendingFor(string $type, int $entityId, float $amount, PaymentMethod $operator): ?Payment
    {
        return Payment::query()
            ->where($type === 'folder' ? 'folder_id' : 'quote_id', $entityId)
            ->where('status', PaymentStatus::Pending->value)
            ->where('amount', $amount)
            ->where('operator', $operator->value)
            ->latest('id')
            ->first();
    }

    /** Store the PENDING payment of a charge (server-side amount, owner as customer). */
    public function createPending(string $type, Folder|Quote $entity, string $reference, float $amount, PaymentMethod $operator): Payment
    {
        $payment = new Payment();
        if ($type === 'folder') {
            $payment->folder_id = $entity->id;
            $payment->description = 'Paiement pour le dossier médical N° ' . $entity->reference;
        } else {
            $payment->quote_id = $entity->id;
            $payment->description = 'Frais de demande de devis.';
        }
        $payment->customer_id = $entity->user_id;
        $payment->reference = $reference;
        $payment->amount = $amount;
        $payment->operator = $operator->value;
        $payment->status = PaymentStatus::Pending->value;
        $payment->time_out = 30;
        $payment->save();

        return $payment;
    }

    /**
     * PENDING payment of a PVit lab test (pvit:sandbox-payment): tied to no
     * folder or quote and to no client, so no real record can end up paid.
     */
    public function createSandboxPending(string $reference, int $amount, PaymentMethod $operator): Payment
    {
        $payment = new Payment();
        $payment->customer_id = '0';
        $payment->description = 'Test sandbox PVit (pvit:sandbox-payment)';
        $payment->reference = $reference;
        $payment->amount = $amount;
        $payment->operator = $operator->value;
        $payment->status = PaymentStatus::Pending->value;
        $payment->time_out = 30;
        $payment->save();

        return $payment;
    }

    /**
     * PENDING payments old enough for their webhook to have arrived, oldest
     * first, bounded so one run stays short.
     *
     * @return Collection<int, Payment>
     */
    public function pendingToReconcile(CarbonInterface $createdBefore, int $limit): Collection
    {
        return Payment::query()
            ->where('status', PaymentStatus::Pending->value)
            ->where('created_at', '<=', $createdBefore)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * REFUSED payments opened since then on a known operator, latest first:
     * the client may have succeeded on the same PVit page after the refusal.
     *
     * @return Collection<int, Payment>
     */
    public function refusedToRecheck(CarbonInterface $since, int $limit): Collection
    {
        return $this->recentlyRefused($since)->limit($limit)->get();
    }

    /** The latest of those for one folder or quote. */
    public function latestRefusedFor(string $type, int $entityId, CarbonInterface $since): ?Payment
    {
        return $this->recentlyRefused($since)
            ->where($type === 'folder' ? 'folder_id' : 'quote_id', $entityId)
            ->first();
    }

    /** @return Builder<Payment> */
    private function recentlyRefused(CarbonInterface $since): Builder
    {
        return Payment::query()
            ->where('status', PaymentStatus::Refused->value)
            ->whereIn('operator', array_column(PaymentMethod::cases(), 'value'))
            ->where('created_at', '>=', $since)
            ->latest('id');
    }

    public function findByReference(string $reference): ?Payment
    {
        return Payment::where('reference', $reference)->first();
    }

    /** Re-read the row under a write lock; call inside a transaction. */
    public function lockForUpdate(Payment $payment): ?Payment
    {
        return Payment::whereKey($payment->getKey())->lockForUpdate()->first();
    }

    /**
     * The folder or quote a payment pays for, under a write lock: two payments
     * of the same record (one per operator) may be confirmed at the same time.
     * Call inside a transaction.
     */
    public function lockEntityOf(Payment $payment): Folder|Quote|null
    {
        if ($payment->folder_id) {
            return Folder::whereKey($payment->folder_id)->lockForUpdate()->first();
        }

        return $payment->quote_id ? Quote::whereKey($payment->quote_id)->lockForUpdate()->first() : null;
    }
}
