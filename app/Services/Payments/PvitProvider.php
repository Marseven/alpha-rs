<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\MobileOperator;
use App\Exceptions\PvitException;
use App\Services\Payments\Pvit\PvitClient;
use Illuminate\Support\Facades\Log;

/**
 * Server-to-server confirmation of a PVit transaction (status API).
 *
 * PVit does not sign its webhooks, so this inquiry is what makes a payment
 * paid. Fails closed: anything other than a SUCCESS for our own reference is
 * "not confirmed", except a FAILED which is final (declined).
 */
final class PvitProvider implements PaymentProviderInterface
{
    public function __construct(private readonly PvitClient $client)
    {
    }

    public function verify(string $reference, ?MobileOperator $operator = null): PaymentVerificationResult
    {
        try {
            $body = $this->client->transactionStatus($reference, $operator);
        } catch (PvitException $e) {
            Log::warning('PVit status inquiry failed', ['reference' => $reference, 'reason' => $e->reason, 'error' => $e->getMessage()]);

            // A 404 is PVit's answer about this transaction; transport, credential,
            // configuration and other HTTP errors say nothing about it.
            return $e->isNotFound()
                ? PaymentVerificationResult::failed('not_found', $reference)
                : PaymentVerificationResult::unavailable($reference);
        }

        if (($body['merchant_reference_id'] ?? null) !== $reference) {
            Log::warning('PVit status inquiry answered for another reference', ['reference' => $reference]);

            return PaymentVerificationResult::failed('reference_mismatch', $reference);
        }

        return match (strtoupper((string) ($body['status'] ?? ''))) {
            'SUCCESS' => PaymentVerificationResult::paid(
                (float) ($body['amount'] ?? 0),
                $reference,
                'XAF',
                isset($body['operator']) ? (string) $body['operator'] : null,
            ),
            'FAILED' => PaymentVerificationResult::declined($reference),
            default => PaymentVerificationResult::failed(strtolower((string) ($body['status'] ?? 'unknown')), $reference),
        };
    }
}
