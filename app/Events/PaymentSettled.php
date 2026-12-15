<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;

/** A payment was confirmed by the provider and moved to PAID (fired once). */
final class PaymentSettled
{
    use Dispatchable;

    public function __construct(public readonly Payment $payment)
    {
    }
}
