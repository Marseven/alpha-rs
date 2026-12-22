<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\MobileOperator;
use App\Services\Payments\PaymentProviderInterface;
use App\Services\Payments\PaymentVerificationResult;

/** Stand-in for the PSP server-to-server status inquiry. */
class FakePaymentProvider implements PaymentProviderInterface
{
    public PaymentVerificationResult $result;

    public int $calls = 0;

    public function __construct()
    {
        $this->result = PaymentVerificationResult::failed('not_set');
    }

    public function verify(string $reference, ?MobileOperator $operator = null): PaymentVerificationResult
    {
        $this->calls++;

        return $this->result;
    }
}
