<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/** Design refresh rule (docs/design/refresh.md): one red button per screen. */
class PaymentPagesDesignTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    private function redButtons(string $html): int
    {
        return substr_count($html, 'bg-accent-600 text-white');
    }

    public function test_quote_to_pay_shows_pay_as_the_only_red_button(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $html = $this->actingAs($owner)->get('/quote/payment/' . $quote->id)->assertOk()->getContent();

        $this->assertSame(1, $this->redButtons($html));
        $this->assertStringContainsString('action="' . url('quote/pay/' . $quote->id) . '"', $html);
    }

    public function test_settled_quote_keeps_the_top_bar_button_red(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $quote->status = 6; // STATUT_DO
        $quote->save();

        $html = $this->actingAs($owner)->get('/quote/payment/' . $quote->id)->assertOk()->getContent();

        $this->assertSame(1, $this->redButtons($html));
        $this->assertStringNotContainsString('quote/pay/' . $quote->id, $html);
    }
}
