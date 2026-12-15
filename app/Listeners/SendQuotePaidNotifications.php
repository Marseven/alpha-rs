<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentSettled;
use App\Models\Quote;
use App\Services\QuoteNotifier;

/**
 * A paid quote request is announced to the client and to Relief Services.
 * This used to happen on the browser return page, so a client who closed the
 * tab paid without anyone being told; it now follows the confirmed payment.
 */
final class SendQuotePaidNotifications
{
    public function __construct(private readonly QuoteNotifier $notifier)
    {
    }

    public function handle(PaymentSettled $event): void
    {
        $quote = $event->payment->quote_id ? Quote::find($event->payment->quote_id) : null;

        if ($quote) {
            $this->notifier->notifyPaid($quote);
        }
    }
}
