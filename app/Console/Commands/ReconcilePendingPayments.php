<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SettlementOutcome;
use App\Models\Payment;
use App\Repositories\PaymentRepository;
use App\Services\Payments\PaymentSettlementService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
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

    /** A payment PVit still cannot confirm after this is dead. */
    private const EXPIRY_HOURS = 24;

    /** Upper bound when PVit cannot be asked at all, so the backlog stays bounded. */
    private const OUTAGE_EXPIRY_HOURS = 24 * 7;

    /** Stop starting new inquiries after this, so a slow PVit cannot pile up runs. */
    private const TIME_BUDGET_SECONDS = 240;

    /** A refused payment may have been accepted since, for as long as its page may be open. */
    private const REFUSED_WINDOW_HOURS = 24;

    /** Each refused payment is asked about at most once in this window. */
    private const REFUSED_CHECK_MINUTES = 30;

    /** Rows read, not calls: those already asked about in the window cost nothing. */
    private const REFUSED_LIMIT = 100;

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

            $outcome = $settlement->settle($payment->reference);
            $label = $this->isOverdue($payment, $outcome) && $settlement->expire($payment)
                ? 'expired'
                : $outcome->value;

            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }

        $recovered = $this->recheckRefused($payments, $settlement, $deadline);

        Log::info('Payments reconciled', ['checked' => $pending->count(), 'outcomes' => $counts, 'refused_then_paid' => $recovered]);
        $this->info($pending->count() . ' paiement(s) vérifié(s) ' . json_encode($counts));

        return self::SUCCESS;
    }

    /**
     * Last resort when a client succeeded after a first refusal but neither
     * the webhook nor the return page could confirm it. Pending payments go
     * first and share the same time budget.
     */
    private function recheckRefused(PaymentRepository $payments, PaymentSettlementService $settlement, CarbonInterface $deadline): int
    {
        $recovered = 0;

        foreach ($payments->refusedToRecheck(now()->subHours(self::REFUSED_WINDOW_HOURS), self::REFUSED_LIMIT) as $payment) {
            if (now()->gte($deadline)) {
                break;
            }

            if (Cache::add('payment:refused-check:' . $payment->reference, true, now()->addMinutes(self::REFUSED_CHECK_MINUTES))
                && $settlement->settle($payment->reference) === SettlementOutcome::Paid) {
                $recovered++;
            }
        }

        return $recovered;
    }

    /** A late webhook can still credit an expired payment (EXPIRED -> PAID). */
    private function isOverdue(Payment $payment, SettlementOutcome $outcome): bool
    {
        $hours = match ($outcome) {
            SettlementOutcome::NotConfirmed => self::EXPIRY_HOURS,
            SettlementOutcome::ProviderUnavailable => self::OUTAGE_EXPIRY_HOURS,
            default => null,
        };

        return $hours !== null && $payment->created_at->lt(now()->subHours($hours));
    }
}
