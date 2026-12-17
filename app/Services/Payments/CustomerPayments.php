<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Repositories\PaymentRepository;

/** What a client may see of their own payments (return page). */
final class CustomerPayments
{
    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly PaymentSettlementService $settlement,
    ) {
    }

    /**
     * The client's payment by reference, or their latest one when the PSP
     * sends them back without a reference. Never another client's (audit C3).
     */
    public function find(int $customerId, ?string $reference): ?Payment
    {
        return $this->payments->findForCustomer($customerId, $reference);
    }

    /**
     * Bring a pending payment up to date by asking PVit server-to-server,
     * through the same settlement rules as the webhook (amount, idempotence,
     * state). Settled payments are not checked again.
     */
    public function refreshStatus(Payment $payment): Payment
    {
        if ((int) $payment->status === PaymentStatus::Pending->value) {
            $this->settlement->settle($payment->reference);
            $payment->refresh();
        }

        return $payment;
    }
}
