<?php

namespace App\Services\Payments;

/**
 * Normalised outcome of a server-to-server payment inquiry.
 *
 * Four cases: paid (successful), declined (the PSP reports a final failure),
 * failed (the PSP answered but cannot confirm yet: pending, ambiguous, unknown)
 * and unavailable (the PSP could not be asked: outage, credentials,
 * configuration). Only paid and declined change a payment.
 */
class PaymentVerificationResult
{
    public const STATUS_DECLINED = 'declined';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public function __construct(
        public bool $successful,
        public float $amount = 0.0,
        public ?string $reference = null,
        public ?string $status = null,
        public ?string $currency = null,
        public ?string $operator = null
    ) {
    }

    public static function paid(float $amount, ?string $reference = null, ?string $currency = 'XAF', ?string $operator = null): self
    {
        return new self(true, $amount, $reference, 'paid', $currency, $operator);
    }

    public static function declined(?string $reference = null): self
    {
        return new self(false, 0.0, $reference, self::STATUS_DECLINED);
    }

    public static function failed(?string $status = 'unverified', ?string $reference = null): self
    {
        return new self(false, 0.0, $reference, $status);
    }

    public static function unavailable(?string $reference = null): self
    {
        return new self(false, 0.0, $reference, self::STATUS_UNAVAILABLE);
    }

    public function isUnavailable(): bool
    {
        return ! $this->successful && $this->status === self::STATUS_UNAVAILABLE;
    }

    public function isDeclined(): bool
    {
        return ! $this->successful && $this->status === self::STATUS_DECLINED;
    }
}
