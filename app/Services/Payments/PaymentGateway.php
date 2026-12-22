<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\DTOs\PaymentInitiation;
use App\Enums\MobileOperator;
use App\Models\Folder;
use App\Models\Quote;

/**
 * Starts a charge with the payment aggregator. Bound to PvitGateway in
 * AppServiceProvider; switching aggregator is a matter of binding.
 */
interface PaymentGateway
{
    /** @return list<MobileOperator> operators a client can pay with right now */
    public function operators(): array;

    /**
     * Never throws for a PSP problem: the failure comes back in the result.
     *
     * @param  'folder'|'quote'  $type
     */
    public function initiate(string $type, Folder|Quote $entity, MobileOperator $operator): PaymentInitiation;
}
