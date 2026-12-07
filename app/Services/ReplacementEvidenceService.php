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

    /** Return shipping labels / receipts: JPG, PNG or PDF, 5 MB each. */
    public const SHIPPING_DOC_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public static function storeShippingDocuments(Request $request, int $maxFiles = 5, string $folder = 'return_shipping_documents'): array
    {
        return self::store($request, $maxFiles, $folder, self::SHIPPING_DOC_TYPES, 5 * 1024 * 1024, 'Shipping labels and receipts must be JPG, PNG or PDF.', 'file');
    }

    /** Stores everything sent under evidence / photos / files and returns the public URLs. */
    public static function store(
        Request $request,
        int $maxFiles,
        string $folder = 'replacement_evidence',
        ?array $types = null,
        ?int $maxBytes = null,
        ?string $typeMessage = null,
        string $noun = 'supporting evidence file',
    ): array {
        $types ??= self::TYPES;
        $maxBytes ??= self::MAX_BYTES;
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
            throw new ReplacementException("You may upload at most {$maxFiles} {$noun}s.");
        }
        foreach ($contents as [$binary, $mime]) {
            if (! isset($types[$mime])) {
                throw new ReplacementException($typeMessage ?? 'Evidence must be an image, a PDF or a video (MP4/MOV).');
            }
            if (strlen($binary) > $maxBytes) {
                throw new ReplacementException('Each ' . ($noun === 'file' ? 'file' : 'evidence file') . ' must be ' . round($maxBytes / 1048576) . ' MB or smaller.');
            }
        }

        return array_map(function ($entry) use ($folder, $types) {
            $path = $folder . '/' . Str::uuid() . '.' . $types[$entry[1]];
            Storage::disk('public')->put($path, $entry[0]);

            return asset('storage/' . $path);
        }, $contents);
    }

    /**
     * Name, type, size and upload time for files this app stored on the public disk,
     * so a customer and staff can see what was sent with a return shipment.
     */
    public static function describeFiles(array $urls, $uploadedAt = null): array
    {
        $prefix = rtrim(asset('storage'), '/') . '/';
        $files = [];
        foreach (array_values(array_unique(array_filter($urls, 'is_string'))) as $url) {
            $path = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : (preg_match('#/storage/(.+)$#', (string) parse_url($url, PHP_URL_PATH), $m) ? $m[1] : null);
            $disk = Storage::disk('public');
            $exists = $path !== null && $disk->exists($path);
            $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $files[] = [
                'url' => $url,
                'name' => basename((string) parse_url($url, PHP_URL_PATH)),
                'type' => $ext === 'pdf' ? 'pdf' : 'image',
                'size' => $exists ? (int) $disk->size($path) : null,
                'uploaded_at' => $uploadedAt ? \Illuminate\Support\Carbon::parse($uploadedAt)->toIso8601String()
                    : ($exists ? \Illuminate\Support\Carbon::createFromTimestamp($disk->lastModified($path))->toIso8601String() : null),
            ];
        }

        return $files;
    }
}
