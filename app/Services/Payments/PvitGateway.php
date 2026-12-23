<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\DTOs\PaymentInitiation;
use App\Enums\PaymentMethod;
use App\Exceptions\PvitException;
use App\Models\Folder;
use App\Models\Quote;
use App\Repositories\PaymentRepository;
use App\Services\PaymentAmountResolver;
use App\Services\Payments\Pvit\PvitAccounts;
use App\Services\Payments\Pvit\PvitClient;
use App\Services\Payments\Pvit\PvitPhone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Starts a charge through a PVit hosted checkout page.
 *
 * The amount is resolved server-side; a PENDING payment is stored only once
 * PVit accepted the request, and the settlement service (webhook) is the only
 * one that will ever move it. Each attempt is traced with a correlation id.
 */
final class PvitGateway implements PaymentGateway
{
    /** Seconds a checkout link is reused, so a double click opens one charge. */
    private const LINK_TTL = 900;

    /** Seconds one initiation may hold its entity lock (PVit timeouts included). */
    private const INIT_LOCK_TTL = 60;

    public function __construct(
        private readonly PvitClient $client,
        private readonly PvitAccounts $accounts,
        private readonly PaymentRepository $payments,
    ) {
    }

    public function operators(): array
    {
        return $this->accounts->operators();
    }

    public function initiate(string $type, Folder|Quote $entity, PaymentMethod $operator): PaymentInitiation
    {
        $trace = (string) Str::uuid();
        $amount = PaymentAmountResolver::for($type, $entity);

        if ($amount <= 0) {
            Log::error('PVit charge aborted: no amount to charge', ['trace' => $trace, 'type' => $type, 'entity_id' => $entity->id]);

            return PaymentInitiation::failed('amount');
        }

        if (in_array((int) $entity->status, PaymentSettlementService::SETTLED_ENTITY_STATUSES, true)) {
            Log::warning('PVit charge refused: already paid', ['trace' => $trace, 'type' => $type, 'entity_id' => $entity->id]);

            return PaymentInitiation::failed('already_paid');
        }

        if ($operator->requiresPhone() && $this->payerPhone($entity, $operator) === null) {
            Log::info('PVit charge refused: no usable phone number', ['trace' => $trace, 'type' => $type, 'entity_id' => $entity->id]);

            return PaymentInitiation::failed('phone');
        }

        // Two simultaneous clicks would both miss the link cache below.
        $lock = Cache::lock("payment:init:{$type}:{$entity->id}", self::INIT_LOCK_TTL);
        if (! $lock->get()) {
            return PaymentInitiation::failed('busy');
        }

        try {
            return $this->start($type, $entity, $amount, $operator, $trace);
        } finally {
            $lock->release();
        }
    }

    private function start(string $type, Folder|Quote $entity, float $amount, PaymentMethod $operator, string $trace): PaymentInitiation
    {
        $pending = $this->payments->latestPendingFor($type, (int) $entity->id, $amount, $operator);
        $cachedLink = $pending ? Cache::get($this->linkKey($pending->reference)) : null;
        if (is_string($cachedLink)) {
            Log::info('PVit charge: reusing the pending checkout link', ['trace' => $trace, 'reference' => $pending->reference]);

            return PaymentInitiation::redirect($cachedLink);
        }

        $reference = 'RS' . Str::upper(Str::random(14));
        Log::info('PVit charge: requesting a checkout link', [
            'trace' => $trace,
            'type' => $type,
            'entity_id' => $entity->id,
            'reference' => $reference,
            'amount' => $amount,
            'operator' => $operator->value,
        ]);

        try {
            $link = $this->client->createPaymentLink(
                $reference,
                (int) round($amount),
                $type === 'folder' ? 'DOSSIER' : 'DEVIS',
                $operator,
                $this->payerPhone($entity, $operator),
            );
        } catch (PvitException $e) {
            return $this->refused($e, $reference, $trace);
        }

        $this->payments->createPending($type, $entity, $reference, $amount, $operator);

        // Without a checkout page PVit already processed the transaction (lab
        // mode): the return page confirms it through the status API. Cached
        // either way, so a second click while the payment is pending goes back
        // there instead of opening a second charge.
        $target = $link->checkoutUrl ?? route('payment.return', ['reference' => $reference]);
        Cache::put($this->linkKey($reference), $target, self::LINK_TTL);
        Log::info($link->checkoutUrl === null ? 'PVit charge: processed by PVit without a checkout page' : 'PVit charge: checkout link issued', [
            'trace' => $trace,
            'reference' => $reference,
        ]);

        return PaymentInitiation::redirect($target);
    }

    /** The client's number, sent to PVit only for a method that requires it. */
    private function payerPhone(Folder|Quote $entity, PaymentMethod $operator): ?string
    {
        return $operator->requiresPhone() ? PvitPhone::format($entity->phone) : null;
    }

    private function refused(PvitException $e, string $reference, string $trace): PaymentInitiation
    {
        Log::log($e->reason === 'configuration' ? 'critical' : 'warning', 'PVit charge: failed', [
            'trace' => $trace,
            'reference' => $reference,
            'reason' => $e->reason,
            'error' => $e->getMessage(),
        ]);

        return PaymentInitiation::failed($e->reason);
    }

    private function linkKey(string $reference): string
    {
        return 'payment:link:' . $reference;
    }
}
