<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\DTOs\PaymentInitiation;
use App\Models\Folder;
use App\Models\Quote;

/**
 * Starts a charge with the payment aggregator. Bound to PvitGateway in
 * AppServiceProvider; switching aggregator is a matter of binding.
 */
interface PaymentGateway
{
    /**
     * Never throws for a PSP problem: the failure comes back in the result.
     *
     * @param  'folder'|'quote'  $type
     */
    public function initiate(string $type, Folder|Quote $entity): PaymentInitiation;
}
