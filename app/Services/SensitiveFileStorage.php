<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Stores sensitive documents (passports, medical reports, exams, devis,
 * dossier pieces) on the PRIVATE local disk (storage/app/private/...), never
 * under public/. Files are only ever served through an authenticated,
 * policy-checked download route.
 */
class SensitiveFileStorage
{
    /** Private disk used for sensitive documents. */
    public const DISK = 'local';

    /** Root folder (relative to the disk) for sensitive files. */
    public const ROOT = 'private';

    /** The only files delete() may erase: one file name, no sub-path. */
    private const PRIVATE_FILE = '~\Aprivate/[a-z]+/(?!\.)[^/\\\\]+\z~';

    private const LEGACY_FILE = '~\A/?upload/quote/(?!\.)[^/\\\\]+\z~';

    /**
     * Store an already-validated uploaded file under private/<category>.
     * Returns the disk-relative path (e.g. "private/quotes/ab12...pdf").
     */
    public static function store(UploadedFile $file, string $category, string $filename): string
    {
        return $file->storeAs(self::ROOT . '/' . trim($category, '/'), $filename, self::DISK);
    }

    /** True when a path points to the private storage area. */
    public static function isPrivate(?string $path): bool
    {
        return is_string($path) && str_starts_with($path, self::ROOT . '/');
    }

    /**
     * Stream a stored document as a download. Handles both the new private
     * paths and the legacy public paths (public/upload/...) so existing rows
     * keep working until they are migrated. Aborts 404 when missing.
     */
    public static function download(?string $path)
    {
        if (empty($path)) {
            abort(404);
        }

        if (Storage::disk(self::DISK)->exists($path)) {
            return Storage::disk(self::DISK)->download($path);
        }

        // Transitional fallback for legacy files still under public/.
        $legacy = public_path(ltrim($path, '/'));
        if (is_file($legacy)) {
            return response()->download($legacy);
        }

        abort(404);
    }

    /**
     * Erase a stored document, private or legacy (public/upload/quote). Any
     * other path, traversal included, is refused. Returns false when the file
     * is refused or could not be erased, true when nothing is left of it.
     */
    public static function delete(?string $path): bool
    {
        if (preg_match(self::PRIVATE_FILE, (string) $path) === 1) {
            $disk = Storage::disk(self::DISK);

            return ! $disk->exists($path) || $disk->delete($path);
        }

        if (preg_match(self::LEGACY_FILE, (string) $path) === 1) {
            $legacy = public_path(ltrim($path, '/'));

            return ! is_file($legacy) || File::delete($legacy);
        }

        return false;
    }

    /**
     * Resolve a stored document to an absolute filesystem path so it can be
     * attached to an e-mail. Handles both private paths and the legacy public
     * ones (same rules as download()). Returns null when the file is missing.
     */
    public static function absolutePath(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        if (Storage::disk(self::DISK)->exists($path)) {
            return Storage::disk(self::DISK)->path($path);
        }

        $legacy = public_path(ltrim($path, '/'));

        return is_file($legacy) ? $legacy : null;
    }
}
