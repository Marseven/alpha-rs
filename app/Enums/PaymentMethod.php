<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Ways a client can pay through PVit. Values are PVit's operator codes, stored
 * in payments.operator and used as keys of services.pvit.accounts.
 */
enum PaymentMethod: string
{
    case Airtel = 'AIRTEL_MONEY';
    case Moov = 'MOOV_MONEY';
    case Card = 'VISA_MASTERCARD';

    public function label(): string
    {
        return match ($this) {
            self::Airtel => 'Airtel Money',
            self::Moov => 'Moov Money',
            self::Card => 'Carte bancaire',
        };
    }

    /** Second line of the choice shown to the client, if any. */
    public function hint(): ?string
    {
        return $this === self::Card ? 'Visa, Mastercard' : null;
    }

    /** "service" of PVit's link API: which hosted page the link opens. */
    public function linkService(): string
    {
        return $this === self::Card ? 'VISA_MASTERCARD' : 'WEB';
    }

    /** PVit requires the client's phone number for a card link only. */
    public function requiresPhone(): bool
    {
        return $this === self::Card;
    }

    /** @return list<self> methods with a mobile money account behind them (KYC and REST APIs) */
    public static function mobileMoney(): array
    {
        return [self::Airtel, self::Moov];
    }
}
