<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PrivateStorage
{
    public const DISK = 'private';

    public const LEGACY_DISK = 'public';

    /**
     * Store an uploaded file on the private disk.
     */
    public static function store(UploadedFile $file, string $directory): string
    {
        return (string) $file->store($directory, self::DISK);
    }

    /**
     * Store an uploaded file with an explicit filename on the private disk.
     */
    public static function storeAs(UploadedFile $file, string $directory, string $name): string
    {
        return (string) $file->storeAs($directory, $name, self::DISK);
    }

    /**
     * Write raw file contents onto the private disk.
     */
    public static function put(string $path, string $contents): bool
    {
        return Storage::disk(self::DISK)->put($path, $contents);
    }

    /**
     * Resolve the disk containing the given path (private first, then public fallback for legacy files).
     */
    public static function resolveDisk(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        if (Storage::disk(self::DISK)->exists($path)) {
            return self::DISK;
        }

        if (Storage::disk(self::LEGACY_DISK)->exists($path)) {
            return self::LEGACY_DISK;
        }

        return null;
    }

    /**
     * Return the absolute filesystem path for a file stored on private or legacy public disk.
     */
    public static function resolvePath(?string $path): ?string
    {
        $disk = self::resolveDisk($path);

        return $disk ? Storage::disk($disk)->path((string) $path) : null;
    }
}
