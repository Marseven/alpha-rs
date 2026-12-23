<?php

declare(strict_types=1);

namespace App\Services\Payments\Pvit;

/** Phone number as PVit expects it in customer_account_number. */
final class PvitPhone
{
    /**
     * Digits only; a Gabonese number goes back to its local form (+241 74… and
     * +241 074… both give 074…). Null when it cannot be a single phone number:
     * letters (an extension), or more than the 15 digits E.164 allows.
     */
    public static function format(?string $phone): ?string
    {
        if (preg_match('/\p{L}/u', (string) $phone) !== 0) {
            return null; // a letter, or not valid UTF-8
        }

        $digits = (string) preg_replace(['/\(0\)/', '/\D/'], '', (string) $phone);
        $digits = (string) preg_replace('/\A(?:00)?2410?(\d{8})\z/', '0$1', $digits);
        $digits = (string) preg_replace('/\A00/', '', $digits);

        return preg_match('/\A\d{8,15}\z/', $digits) === 1 ? $digits : null;
    }
}
