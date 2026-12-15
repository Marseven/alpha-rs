<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Payment;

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
}
