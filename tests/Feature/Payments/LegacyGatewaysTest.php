<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * PVit is the only payment aggregator. E-Billing is removed and Singpay is
 * dormant: neither may be reachable from the outside nor wired in the app.
 */
class LegacyGatewaysTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    public function test_ebilling_webhook_route_is_gone(): void
    {
        $this->postJson('/notify/ebilling', ['reference' => 'REF', 'amount' => 100])
            ->assertNotFound();
    }

    public function test_ebilling_callback_route_is_gone(): void
    {
        $owner = $this->makeUser();
        $folder = $this->makeFolder($owner);

        $this->actingAs($owner)
            ->get('/callback-ebilling/folder/' . $folder->id)
            ->assertNotFound();
    }

    public function test_ebilling_provider_and_config_are_gone(): void
    {
        $this->assertFalse(class_exists('App\\Services\\Payments\\EbillingProvider'));
        $this->assertNull(config('services.ebilling'));
    }
}
