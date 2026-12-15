<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentProviderInterface;
use App\Services\Payments\PvitGateway;
use App\Services\Payments\PvitProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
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

    public function test_singpay_webhook_route_is_gone(): void
    {
        $this->postJson('/notify/singpay', ['transaction' => ['reference' => 'REF', 'result' => 'Success']])
            ->assertNotFound();
    }

    public function test_no_route_leads_to_a_legacy_gateway(): void
    {
        $legacy = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri() . ' ' . $route->getActionName())
            ->filter(fn (string $line) => preg_match('/singpay|ebilling/i', $line));

        $this->assertSame([], $legacy->values()->all());
    }

    public function test_pvit_is_the_bound_gateway_and_provider(): void
    {
        $this->assertInstanceOf(PvitGateway::class, app(PaymentGateway::class));
        $this->assertInstanceOf(PvitProvider::class, app(PaymentProviderInterface::class));
        $this->assertNull(config('services.singpay'), 'Singpay configuration must stay commented out.');
    }

    /** Singpay code is kept for a possible reactivation, but nothing may use it. */
    public function test_nothing_in_the_app_calls_singpay(): void
    {
        $offenders = collect(File::allFiles(app_path()))
            ->reject(fn ($file) => str_starts_with($file->getFilename(), 'Singpay'))
            ->filter(fn ($file) => preg_match('/Singpay(Gateway|Provider)|services\.singpay/', $file->getContents()) === 1)
            ->map(fn ($file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $offenders);
    }
}
