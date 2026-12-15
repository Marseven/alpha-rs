<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SettlementOutcome;
use App\Repositories\PaymentRepository;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * PVit: without a callback, a transaction is neither failed nor successful;
 * query the status API. Pending payments past the webhook's grace period are
 * settled through the same service as the webhook, and the ones still
 * unconfirmed after a day are expired.
 */
final class ReconcilePendingPayments extends Command
{
    /** Let the webhook arrive first (PVit suggests ~3 minutes). */
    private const GRACE_MINUTES = 3;

    /** A mobile money payment still unconfirmed after this is dead. */
    private const EXPIRY_HOURS = 24;

    /** Stop starting new inquiries after this, so a slow PVit cannot pile up runs. */
    private const TIME_BUDGET_SECONDS = 240;

    protected $signature = 'payments:reconcile {--limit=50 : Maximum number of payments checked in one run}';

    protected $description = 'Settle or expire pending payments whose PVit webhook did not arrive';

    public function handle(PaymentRepository $payments, PaymentSettlementService $settlement): int
    {
        $pending = $payments->pendingToReconcile(now()->subMinutes(self::GRACE_MINUTES), max(1, (int) $this->option('limit')));
        $counts = [];
        $deadline = now()->addSeconds(self::TIME_BUDGET_SECONDS);

        foreach ($pending as $payment) {
            if (now()->gte($deadline)) {
                $counts['deferred'] = $pending->count() - array_sum($counts);
                break;
            }

            $label = $settlement->settle($payment->reference)->value;

            if ($label === SettlementOutcome::NotConfirmed->value
                && $payment->created_at->lt(now()->subHours(self::EXPIRY_HOURS))
                && $settlement->expire($payment)) {
                $label = 'expired';
            }

            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }

        Log::info('Payments reconciled', ['checked' => $pending->count(), 'outcomes' => $counts]);
        $this->info($pending->count() . ' paiement(s) vérifié(s) ' . json_encode($counts));

        return self::SUCCESS;
    }
}
