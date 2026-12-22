<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Folder;
use App\Models\Quote;
use Illuminate\Support\Facades\Log;

/**
 * Deletes a quote together with the patient's documents attached to it.
 */
final class QuoteDeletionService
{
    /** Quote columns that hold the path of a document. */
    private const DOCUMENT_COLUMNS = ['join_piece_passport', 'join_piece_rapport', 'join_piece_exam', 'devis'];

    /**
     * The row goes first: a failed deletion must not leave a quote without its
     * documents, whereas a leftover file is only logged.
     */
    public function delete(Quote $quote): bool
    {
        $paths = array_unique(array_filter($quote->only(self::DOCUMENT_COLUMNS)));

        if (! $quote->delete()) {
            return false;
        }

        foreach ($paths as $path) {
            if (! $this->isStillUsed($path) && ! SensitiveFileStorage::delete($path)) {
                Log::warning('Quote document not erased', ['quote_id' => $quote->id]);
            }
        }

        return true;
    }

    /** A folder created from a quote shares its file (FolderController::quote). */
    private function isStillUsed(string $path): bool
    {
        return Folder::where('join_piece', $path)->exists()
            || Quote::whereAny(self::DOCUMENT_COLUMNS, $path)->exists();
    }
}
