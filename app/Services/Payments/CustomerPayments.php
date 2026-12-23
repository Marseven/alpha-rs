<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Repositories\PaymentRepository;
use Illuminate\Support\Facades\Cache;

/** What a client may see of their own payments (return page). */
final class CustomerPayments
{
    /** One status inquiry per payment in this window, whatever the reloads and tabs. */
    private const CHECK_INTERVAL_SECONDS = 15;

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
     * Bring a payment that may still change up to date by asking PVit
     * server-to-server, through the same settlement rules as the webhook
     * (amount, idempotence, state). A paid payment is not checked.
     */
    public function refreshStatus(Payment $payment): Payment
    {
        $due = $this->mayStillChange($payment)
            && Cache::add('payment:return-check:' . $payment->reference, true, self::CHECK_INTERVAL_SECONDS);

        if ($due) {
            $this->settlement->settle($payment->reference);
            $payment->refresh();
        }

        return $payment;
    }

    /** Pending, refused or expired: PVit may still confirm a later attempt on the same page. */
    private function mayStillChange(Payment $payment): bool
    {
        $status = (int) $payment->status;

        return in_array($status, [PaymentStatus::Pending->value, PaymentStatus::Refused->value], true)
            || ($status === PaymentStatus::Cancelled->value && $payment->expired_at !== null);
    }
}
