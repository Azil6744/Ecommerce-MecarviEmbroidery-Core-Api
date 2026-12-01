<?php

namespace App\Services;

use App\Exceptions\ReplacementException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Only real image / video / PDF files count as evidence. Plain text and links are ignored. */
class ReplacementEvidenceService
{
    private const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov',
    ];

    private const MAX_BYTES = 10 * 1024 * 1024;

    /** Stores everything sent under evidence / photos / files and returns the public URLs. */
    public static function store(Request $request, int $maxFiles, string $folder = 'replacement_evidence'): array
    {
        $contents = [];
        foreach (['evidence', 'photos', 'files'] as $field) {
            foreach (array_filter((array) $request->file($field, [])) as $file) {
                if (! $file instanceof UploadedFile || ! $file->isValid()) {
                    throw new ReplacementException('One of the evidence files could not be uploaded. Please try again.');
                }
                $contents[] = [$file->get(), (string) $file->getMimeType()];
            }
            foreach ((array) $request->input($field, []) as $entry) {
                $entry = is_array($entry) ? ($entry['url'] ?? $entry['dataUrl'] ?? '') : $entry;
                if (is_string($entry) && preg_match('#^data:[\w.+-]+/[\w.+-]+;base64,(.+)$#s', $entry, $m)) {
                    $binary = base64_decode($m[1], true);
                    if ($binary === false) {
                        throw new ReplacementException('One of the evidence files could not be read.');
                    }
                    $contents[] = [$binary, (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary)];
                }
            }
        }

        if (count($contents) > $maxFiles) {
            throw new ReplacementException("You may upload at most {$maxFiles} supporting evidence files.");
        }
        foreach ($contents as [$binary, $mime]) {
            if (! isset(self::TYPES[$mime])) {
                throw new ReplacementException('Evidence must be an image, a PDF or a video (MP4/MOV).');
            }
            if (strlen($binary) > self::MAX_BYTES) {
                throw new ReplacementException('Each evidence file must be 10 MB or smaller.');
            }
        }

        return array_map(function ($entry) use ($folder) {
            $path = $folder . '/' . Str::uuid() . '.' . self::TYPES[$entry[1]];
            Storage::disk('public')->put($path, $entry[0]);

            return asset('storage/' . $path);
        }, $contents);
    }
}
