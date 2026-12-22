<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Quote;
use App\Models\SecurityPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Deleting a quote must erase the patient's documents with it, but never a
 * file still used elsewhere: a folder created from a quote points to the very
 * same file (FolderController::quote copies the path, not the document).
 */
class QuoteDocumentsDeletionTest extends TestCase
{
    use RefreshDatabase, CreatesDomainData;

    private const LEGACY = '/upload/quote/test-quote-documents-deletion.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        File::delete(public_path(ltrim(self::LEGACY, '/')));
        parent::tearDown();
    }

    public function test_deleting_a_quote_erases_its_documents(): void
    {
        $quote = $this->quoteWithDocuments('a');

        $this->deleteAsAdmin($quote)->assertSessionHas('success');

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        Storage::disk('local')->assertMissing([
            'private/quotes/a-passport.pdf', 'private/quotes/a-rapport.pdf',
            'private/quotes/a-exam.pdf', 'private/quotes/a-devis.pdf',
        ]);
    }

    public function test_a_document_still_used_by_a_folder_is_kept(): void
    {
        $quote = $this->quoteWithDocuments('a');
        $folder = $this->makeFolder($this->makeUser());
        $folder->join_piece = $quote->join_piece_rapport;
        $folder->save();

        $this->deleteAsAdmin($quote);

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        Storage::disk('local')->assertExists('private/quotes/a-rapport.pdf');
        Storage::disk('local')->assertMissing('private/quotes/a-passport.pdf');
    }

    public function test_a_document_still_used_by_another_quote_is_kept(): void
    {
        $quote = $this->quoteWithDocuments('a');
        $other = $this->quoteWithDocuments('b');
        $other->devis = $quote->join_piece_exam;
        $other->save();

        $this->deleteAsAdmin($quote);

        Storage::disk('local')->assertExists([
            'private/quotes/a-exam.pdf', 'private/quotes/b-passport.pdf', 'private/quotes/b-rapport.pdf',
        ]);
    }

    public function test_a_legacy_public_document_is_erased(): void
    {
        $quote = $this->quoteWithDocuments('a');
        $quote->devis = self::LEGACY;
        $quote->save();
        File::ensureDirectoryExists(public_path('upload/quote'));
        File::put(public_path(ltrim(self::LEGACY, '/')), 'legacy');

        $this->deleteAsAdmin($quote);

        $this->assertFileDoesNotExist(public_path(ltrim(self::LEGACY, '/')));
    }

    public function test_a_path_outside_the_document_folders_is_never_erased(): void
    {
        $quote = $this->quoteWithDocuments('a');
        $quote->join_piece_passport = '/upload/quote/../../index.php';
        $quote->join_piece_rapport = 'private/quotes/../../keep.txt';
        $quote->join_piece_exam = '/robots.txt';
        $quote->save();
        Storage::disk('local')->put('keep.txt', 'keep');

        $this->deleteAsAdmin($quote);

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        $this->assertFileExists(public_path('index.php'));
        $this->assertFileExists(public_path('robots.txt'));
        Storage::disk('local')->assertExists('keep.txt');
    }

    public function test_editing_quotes_does_not_allow_deleting_them(): void
    {
        $quote = $this->quoteWithDocuments('a');
        $editor = $this->makeAdmin();
        $this->grantOnQuotes((int) $editor->security_role_id, ['updat' => 'on', 'del' => null]);

        $this->actingAs($editor)->post('/admin/quote/' . $quote->id, ['delete' => 'true'])->assertForbidden();

        $this->assertDatabaseHas('quotes', ['id' => $quote->id]);
        Storage::disk('local')->assertExists('private/quotes/a-passport.pdf');
    }

    public function test_a_document_that_cannot_be_erased_is_reported_and_does_not_stop_the_others(): void
    {
        Log::spy();
        $quote = $this->quoteWithDocuments('a');
        // Flysystem throws on a control character in a path.
        $quote->join_piece_passport = "private/quotes/patient\x01name.pdf";
        $quote->save();

        $this->deleteAsAdmin($quote)->assertSessionHas('error');

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        Storage::disk('local')->assertMissing(['private/quotes/a-rapport.pdf', 'private/quotes/a-exam.pdf', 'private/quotes/a-devis.pdf']);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['quote_id'] === $quote->id
                && $context['column'] === 'join_piece_passport'
                && ! str_contains(json_encode($context), 'name.pdf')
        );
    }

    public function test_the_confirmation_warns_that_documents_are_erased(): void
    {
        $this->quoteWithDocuments('a');

        $this->actingAs($this->makeAdmin())->get('/admin/list-quotes')
            ->assertOk()
            ->assertSee('Ses documents seront aussi effacés');
    }

    private function quoteWithDocuments(string $prefix): Quote
    {
        $quote = $this->makeQuote($this->makeUser());
        $columns = ['passport' => 'join_piece_passport', 'rapport' => 'join_piece_rapport', 'exam' => 'join_piece_exam', 'devis' => 'devis'];
        foreach ($columns as $name => $column) {
            $path = "private/quotes/{$prefix}-{$name}.pdf";
            Storage::disk('local')->put($path, 'document');
            $quote->{$column} = $path;
        }
        $quote->save();

        return $quote;
    }

    /** @param array<string, ?string> $flags */
    private function grantOnQuotes(int $roleId, array $flags): void
    {
        $permission = new SecurityPermission();
        $permission->name = 'Quotes';
        $permission->description = 'Devis';
        $permission->save();

        DB::table('security_role_permission')->insert($flags + [
            'security_role_id' => $roleId,
            'security_permission_id' => $permission->id,
        ]);
    }

    private function deleteAsAdmin(Quote $quote): TestResponse
    {
        return $this->actingAs($this->makeAdmin())->post('/admin/quote/' . $quote->id, ['delete' => 'true']);
    }
}
