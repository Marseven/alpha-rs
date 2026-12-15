<?php

declare(strict_types=1);

namespace App\Enums;

/** What PaymentSettlementService did with a payment notification. */
enum SettlementOutcome: string
{
    case Paid = 'paid';
    case AlreadySettled = 'already_settled';
    case Declined = 'declined';
    case NotConfirmed = 'not_confirmed';
    /** The PSP could not be asked (outage, credentials): nothing is concluded. */
    case ProviderUnavailable = 'provider_unavailable';
    case AmountMismatch = 'amount_mismatch';
    case UnknownReference = 'unknown_reference';
    case InvalidState = 'invalid_state';
}
