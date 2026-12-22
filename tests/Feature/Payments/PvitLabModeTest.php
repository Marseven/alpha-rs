<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/**
 * PVIT_LAB=true: PVit runs on its lab account, where a simulated "success"
 * would credit a real quote or folder (Elite costs 1 000 XAF) without any
 * money received. Only an admin may start a charge, to run the lab tests.
 */
class PvitLabModeTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    private const UNAVAILABLE = 'Le paiement en ligne est momentanément indisponible.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => $this->linkResponse(),
        ]);
    }

    public function test_lab_mode_is_off_unless_configured(): void
    {
        $this->assertFalse(config('services.pvit.lab'));
    }

    public function test_in_lab_mode_a_client_cannot_start_a_quote_payment(): void
    {
        config(['services.pvit.lab' => true]);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)
            ->from('/quote/payment/' . $quote->id)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('/quote/payment/' . $quote->id)
            ->assertSessionHas('error', self::UNAVAILABLE);

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    public function test_in_lab_mode_a_client_cannot_start_a_folder_payment(): void
    {
        config(['services.pvit.lab' => true]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/folder/pay/' . $this->makeFolder($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error', self::UNAVAILABLE);

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    public function test_in_lab_mode_an_admin_can_start_a_payment(): void
    {
        config(['services.pvit.lab' => true]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post('/quote/pay/' . $this->makeQuote($admin)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/link'));
        $this->assertSame(1, Payment::count());
    }

    public function test_outside_lab_mode_a_client_pays_as_before(): void
    {
        config(['services.pvit.lab' => false]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        $this->assertSame(1, Payment::count());
    }

    public function test_in_lab_mode_an_admin_is_told_on_the_payment_page(): void
    {
        config(['services.pvit.lab' => true]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get('/quote/payment/' . $this->makeQuote($admin)->id)
            ->assertOk()
            ->assertSee('Mode test PVit');
    }

    public function test_the_lab_notice_is_shown_to_admins_only_in_lab_mode(): void
    {
        $owner = $this->makeUser();
        $admin = $this->makeAdmin();

        config(['services.pvit.lab' => true]);
        $this->actingAs($owner)->get('/quote/payment/' . $this->makeQuote($owner)->id)->assertDontSee('Mode test PVit');

        config(['services.pvit.lab' => false]);
        $this->actingAs($admin)->get('/quote/payment/' . $this->makeQuote($admin)->id)->assertDontSee('Mode test PVit');
    }
}
