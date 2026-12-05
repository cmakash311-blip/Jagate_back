<?php

namespace App\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unified, pluggable file storage service backed by Laravel Filesystem.
 * Uses local storage (outside web root) now and switches to free-tier R2/S3 via .env later.
 */
class FileStorageService
{
    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /**
     * Store an uploaded image/document under a society-isolated directory.
     *
     * @param  array<int, string>  $allowedMimes
     */
    public function storeSocietyFile(
        UploadedFile $file,
        int $societyId,
        string $folder,
        string $visibility = 'private',
        array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'],
        int $maxBytes = 2097152,
    ): string {
        if ($societyId <= 0) {
            throw new \InvalidArgumentException('Society ID must be positive.');
        }

        if (! $file->isValid()) {
            throw new \InvalidArgumentException('Uploaded file is invalid.');
        }

        if (($file->getSize() ?? 0) <= 0 || $file->getSize() > $maxBytes) {
            throw new \InvalidArgumentException('File exceeds maximum allowed size.');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false) {
            throw new \InvalidArgumentException('Cannot read uploaded file.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($realPath);
        if (! is_string($detectedMime) || ! in_array($detectedMime, $allowedMimes, true)) {
            throw new \InvalidArgumentException('Unsupported or disallowed file type.');
        }

        $ext = self::MIME_TO_EXT[$detectedMime] ?? null;
        if ($ext === null) {
            throw new \InvalidArgumentException('Unmapped file extension.');
        }

        // TODO(security): Integrate ClamAV/cloud malware scanning and PDF/image CDR sanitization before permanent storage in Phase 11.

        $safeFolder = trim(preg_replace('/[^a-zA-Z0-9_-]/', '', $folder) ?? '', '/');
        if ($safeFolder === '') {
            $safeFolder = 'general';
        }

        $diskName = $this->resolveDisk($visibility);
        $directory = "societies/{$societyId}/{$safeFolder}";
        $filename = Str::uuid()->toString().'.'.$ext;
        $relativePath = "{$directory}/{$filename}";

        Storage::disk($diskName)->putFileAs($directory, $file, $filename);

        return "{$diskName}:{$relativePath}";
    }

    public function deleteStoredPath(?string $storedPath): void
    {
        if ($storedPath === null || $storedPath === '' || ! str_contains($storedPath, ':')) {
            return;
        }

        [$diskName, $relativePath] = explode(':', $storedPath, 2);
        if (! $this->isValidRelativePath($relativePath)) {
            return;
        }

        if (in_array($diskName, ['local', 'public', 's3'], true)) {
            Storage::disk($diskName)->delete($relativePath);
        }
    }

    public function streamFile(string $storedPath, bool $asAttachment = false): StreamedResponse
    {
        if (! str_contains($storedPath, ':')) {
            abort(404);
        }

        [$diskName, $relativePath] = explode(':', $storedPath, 2);
        if (! in_array($diskName, ['local', 'public', 's3'], true) || ! $this->isValidRelativePath($relativePath)) {
            abort(404);
        }

        $disk = Storage::disk($diskName);
        if (! $disk->exists($relativePath)) {
            abort(404);
        }

        $mime = $disk->mimeType($relativePath) ?: 'application/octet-stream';
        $disposition = $asAttachment ? 'attachment' : 'inline';
        $filename = basename($relativePath);

        return response()->stream(function () use ($disk, $relativePath): void {
            $stream = $disk->readStream($relativePath);
            if ($stream !== false) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => "{$disposition}; filename=\"{$filename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $diskName === 'public' ? 'public, max-age=3600' : 'no-store, private',
        ]);
    }

    /**
     * Calculate total bytes used across public & private disks for a society.
     */
    public function getSocietyStorageBytes(int $societyId): int
    {
        if ($societyId <= 0) {
            return 0;
        }

        $prefix = "societies/{$societyId}";
        $total = 0;

        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if (! $disk->exists($prefix)) {
                continue;
            }
            foreach ($disk->allFiles($prefix) as $filePath) {
                $total += (int) $disk->size($filePath);
            }
        }

        return $total;
    }

    private function resolveDisk(string $visibility): string
    {
        $configured = config('filesystems.default', 'local');
        if ($configured === 's3') {
            return 's3';
        }

        return $visibility === 'public' ? 'public' : 'local';
    }

    private function isValidRelativePath(string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return false;
        }

        return str_starts_with($path, 'societies/');
    }
}
