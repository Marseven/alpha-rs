<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\DTOs\PaymentInitiation;
use App\Enums\PaymentMethod;
use App\Models\Folder;
use App\Models\Quote;
use App\Models\User;

/**
 * Starts a charge with the payment aggregator. Bound to PvitGateway in
 * AppServiceProvider; switching aggregator is a matter of binding.
 */
interface PaymentGateway
{
    /** @return list<PaymentMethod> methods this user can pay with right now */
    public function operators(?User $user): array;

    /**
     * Never throws for a PSP problem: the failure comes back in the result.
     *
     * @param  'folder'|'quote'  $type
     */
    public function initiate(string $type, Folder|Quote $entity, PaymentMethod $operator): PaymentInitiation;
}
