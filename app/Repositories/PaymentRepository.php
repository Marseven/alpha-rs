<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\PaymentStatus;
use App\Models\Folder;
use App\Models\Payment;
use App\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/** Read access to payments, always scoped to who may see them. */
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

    /** The PENDING payment already opened for this entity at this amount, if any. */
    public function latestPendingFor(string $type, int $entityId, float $amount): ?Payment
    {
        return Payment::query()
            ->where($type === 'folder' ? 'folder_id' : 'quote_id', $entityId)
            ->where('status', PaymentStatus::Pending->value)
            ->where('amount', $amount)
            ->latest('id')
            ->first();
    }

    /** Store the PENDING payment of a charge (server-side amount, owner as customer). */
    public function createPending(string $type, Folder|Quote $entity, string $reference, float $amount): Payment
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
}
