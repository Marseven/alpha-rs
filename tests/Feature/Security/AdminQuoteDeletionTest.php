<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression: the "Supprimer" button of the back-office quote list posted to
 * /admin/quote/{id} while only /admin/quotes/{quotes} was declared (404), and
 * that parameter name did not bind the controller's $quote.
 */
class AdminQuoteDeletionTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    public function test_the_delete_button_removes_only_its_own_quote(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $other = $this->makeQuote($owner);

        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post($this->deleteActionOf($quote, $admin), ['delete' => 'true'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        $this->assertDatabaseHas('quotes', ['id' => $other->id]);
    }

    public function test_a_client_cannot_delete_a_quote(): void
    {
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $action = $this->deleteActionOf($quote, $this->makeAdmin());

        $this->actingAs($owner)->post($action, ['delete' => 'true']);

        $this->assertDatabaseHas('quotes', ['id' => $quote->id]);
    }

    public function test_a_guest_cannot_delete_a_quote(): void
    {
        $quote = $this->makeQuote($this->makeUser());

        $this->post('/admin/quote/' . $quote->id, ['delete' => 'true'])->assertRedirect();

        $this->assertDatabaseHas('quotes', ['id' => $quote->id]);
    }

    /** The URL the page really submits to, so that view and route cannot drift apart. */
    private function deleteActionOf(Quote $quote, User $admin): string
    {
        $html = (string) $this->actingAs($admin)->get('/admin/list-quotes')->assertOk()->getContent();
        $pattern = '~<form action="([^"]+/' . $quote->id . ')" method="POST">\s*<input[^>]+name="_token"[^>]*>\s*<input type="hidden" name="delete"~';
        $this->assertSame(1, preg_match($pattern, $html, $match), 'No delete form for the quote on the page.');

        return $match[1];
    }
}
