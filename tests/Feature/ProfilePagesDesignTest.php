<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\CreatesDomainData;
use Tests\TestCase;

/** Design refresh rule (docs/design/refresh.md): one red button per screen. */
class ProfilePagesDesignTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    /** @return array<string, array{string}> */
    public static function profileForms(): array
    {
        return ['information' => ['/user/'], 'password' => ['/userpassword/']];
    }

    #[DataProvider('profileForms')]
    public function test_profile_form_shows_save_as_the_only_red_button(string $path): void
    {
        $user = $this->makeUser();

        $html = $this->actingAs($user)->get($path . $user->id)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'bg-accent-600 text-white'));
        $this->assertMatchesRegularExpression('/<button[^>]*type="submit"[^>]*bg-accent-600 text-white/', $html);
    }
}
