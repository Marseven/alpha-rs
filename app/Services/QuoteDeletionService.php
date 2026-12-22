<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Folder;
use App\Models\Quote;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Deletes a quote together with the patient's documents attached to it.
 */
final class QuoteDeletionService
{
    /** Quote columns that hold the path of a document. */
    private const DOCUMENT_COLUMNS = ['join_piece_passport', 'join_piece_rapport', 'join_piece_exam', 'devis'];

    /**
     * The row goes first: a failed deletion must not leave a quote without its
     * documents, whereas a leftover file is reported.
     *
     * @return bool false when a document could not be erased (quote deleted anyway)
     *
     * @throws RuntimeException when the quote itself was not deleted
     */
    public function delete(Quote $quote): bool
    {
        $paths = array_unique(array_filter($quote->only(self::DOCUMENT_COLUMNS)));

        if (! $quote->delete()) {
            throw new RuntimeException('The quote was not deleted.');
        }

        $erased = true;
        foreach ($paths as $column => $path) {
            $erased = $this->erase((int) $quote->id, $column, $path) && $erased;
        }

        return $erased;
    }

    private function erase(int $quoteId, string $column, string $path): bool
    {
        $error = 'refused';

        try {
            if ($this->isStillUsed($path) || SensitiveFileStorage::delete($path)) {
                return true;
            }
        } catch (Throwable $e) {
            $error = $e::class; // its message may hold the path, hence a patient's name
        }

        Log::warning('Quote document not erased', [
            'quote_id' => $quoteId,
            'column' => $column,
            'path_sha256' => hash('sha256', $path),
            'error' => $error,
        ]);

        return false;
    }

    /** A folder created from a quote shares its file (FolderController::quote). */
    private function isStillUsed(string $path): bool
    {
        return Folder::where('join_piece', $path)->exists()
            || Quote::whereAny(self::DOCUMENT_COLUMNS, $path)->exists();
    }
}
