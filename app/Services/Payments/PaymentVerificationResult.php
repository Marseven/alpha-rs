<?php

namespace App\Services\Payments;

/**
 * Normalised outcome of a server-to-server payment inquiry.
 *
 * Three cases: paid (successful), declined (the PSP reports a final failure)
 * and failed (could not confirm yet: pending, ambiguous, transport error,
 * missing configuration — the payment must stay pending).
 */
class PaymentVerificationResult
{
    public const STATUS_DECLINED = 'declined';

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

    public function isDeclined(): bool
    {
        return ! $this->successful && $this->status === self::STATUS_DECLINED;
    }
}
