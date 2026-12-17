<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * What PVit gave for a payment link: a checkout page to send the client to,
 * or none because PVit already processed the transaction itself (lab mode
 * simulates it and answers one of our redirect codes instead of a page).
 */
final readonly class PvitPaymentLink
{
    private function __construct(public ?string $checkoutUrl)
    {
    }

    public static function checkout(string $url): self
    {
        return new self($url);
    }

    public static function processedWithoutCheckout(): self
    {
        return new self(null);
    }
}
