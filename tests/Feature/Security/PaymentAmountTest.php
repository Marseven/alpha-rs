<?php

namespace Tests\Feature\Security;

use App\Services\PaymentAmountResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Payment amounts must be centralized and consistent across gateways so the
 * webhook amount-check (which compares the reported amount to the stored one)
 * cannot be bypassed by a per-gateway discrepancy.
 */
class PaymentAmountTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    public function test_quote_amount_is_the_service_price(): void
    {
        // The quote fee follows the chosen service price (what the devis page
        // shows), not a flat config fee — so the gateway bills what the client sees.
        $service = $this->makeService();
        $service->price = '1234';
        $service->save();
        $quote = $this->makeQuote($this->makeUser(), $service);

        $this->assertSame(1234.0, PaymentAmountResolver::forQuote($quote));
    }

    public function test_folder_amount_is_service_price_plus_folder_price(): void
    {
        $service = $this->makeService(); // price 50000
        $owner = $this->makeUser();
        $folder = $this->makeFolder($owner, $service);
        $folder->price = 2500;
        $folder->save();

        $this->assertSame(52500.0, PaymentAmountResolver::forFolder($folder));
    }
}
