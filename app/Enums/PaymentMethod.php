<?php

declare(strict_types=1);

namespace App\Enums;

/** Mobile money operators a client can pay with; values are PVit's operator codes. */
enum PaymentMethod: string
{
    case Airtel = 'AIRTEL_MONEY';
    case Moov = 'MOOV_MONEY';

    public function label(): string
    {
        return match ($this) {
            self::Airtel => 'Airtel Money',
            self::Moov => 'Moov Money',
        };
    }
}
