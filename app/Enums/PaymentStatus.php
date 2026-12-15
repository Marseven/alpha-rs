<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Payment-related statuses. The values mirror the legacy STATUT_* define()s of
 * the base Controller (shared by payments, quotes and folders), which are only
 * defined once that file is loaded — so services and console commands use this
 * enum instead. PaymentSettlementServiceTest guards the mapping.
 */
enum PaymentStatus: int
{
    case Pending = 1;
    case Refused = 3;
    /** Expired: nobody could confirm it within a day (STATUT_CANCEL). */
    case Cancelled = 4;
    case Paid = 5;
}
