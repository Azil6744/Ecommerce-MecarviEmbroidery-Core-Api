<?php

namespace App\Services;

use App\Models\EcommerceOrderProof;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Proof versions and proof replies.
 *
 * A proof keeps ONE record through V1, V2, V3…, so its conversation and revision count carry over.
 * The files of earlier versions are kept in `details.version_history` (team only).
 */
class OrderProofRevisionService
{
    public const ATTACHMENT_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'svg', 'ai', 'eps', 'dst', 'pes', 'exp', 'jef', 'vp3', 'xxx', 'zip'];

    private const DEFAULT_TIMEZONE = 'America/New_York';

    /* ------------------------------------------------------------------ replies */

    /** Validation for `attachments[]`. Machine files (DST, PES…) have no known mime type, so the extension is checked. */
    public static function attachmentRules(): array
    {
        return [
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'max:10240', function ($attribute, $value, $fail) {
                if ($value instanceof UploadedFile && ! in_array(strtolower($value->getClientOriginalExtension()), self::ATTACHMENT_EXTENSIONS, true)) {
                    $fail($value->getClientOriginalName() . ' is not a supported file type.');
                }
            }],
        ];
    }

    /** @return array<int, array{name: string, path: string, size: int, mime: ?string}> */
    public static function storeAttachments(Request $request, EcommerceOrderProof $proof): array
    {
        $stored = [];
        foreach ((array) $request->file('attachments', []) as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $name = Str::random(40) . '.' . strtolower($file->getClientOriginalExtension());
                $stored[] = [
                    'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                    'path' => '/storage/' . $file->storeAs("order-proofs/{$proof->id}/replies", $name, 'public'),
                    'size' => (int) $file->getSize(),
                    'mime' => $file->getClientMimeType(),
                ];
            }
        }

        return $stored;
    }

    /** Attachments of a comment with public URLs. */
    public static function attachmentPayload(?array $metadata): array
    {
        return array_values(array_map(fn ($a) => [
            'name' => $a['name'] ?? 'File',
            'size' => (int) ($a['size'] ?? 0),
            'mime' => $a['mime'] ?? null,
            'url' => EcommerceOrderProof::normalizeStorageUrl($a['path'] ?? null),
        ], array_filter((array) ($metadata['attachments'] ?? []), 'is_array')));
    }

    /** Manage Proof "Allow customer to reply to this proof" (on unless the team turned it off). */
    public static function repliesAllowed(EcommerceOrderProof $proof): bool
    {
        return (bool) (($proof->metadata ?? [])['allow_customer_reply'] ?? true);
    }

    /** Manage Proof "Email customer when proof is sent" (on unless the team turned it off). */
    public static function emailsCustomer(EcommerceOrderProof $proof): bool
    {
        return (bool) (($proof->metadata ?? [])['notify_customer'] ?? true);
    }

    /** Tells the customer a proof is ready, unless the team turned that email off for this proof. */
    public static function notifyProofSent(EcommerceOrderProof $proof, ?string $message = null): void
    {
        if (! self::emailsCustomer($proof)) {
            return;
        }
        try {
            app(EmailNotificationService::class)->sendProofEvent(self::versionOf($proof) === 'V1' ? 'order_proof_ready' : 'order_proof_revised', $proof, [
                'proof_version' => self::versionOf($proof),
                'comment_text' => $message ?: 'Your order design proof is ready for review.',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed to notify customer of order proof: ' . $e->getMessage());
        }
    }

    /* ----------------------------------------------------------------- versions */

    /** "v2 (2 of 3)", "2" and "V2" are all "V2". */
    public static function normalizeVersion(?string $version): ?string
    {
        return preg_match('/(\d{1,3})/', (string) $version, $m) ? 'V' . (int) $m[1] : null;
    }

    public static function versionOf(EcommerceOrderProof $proof): string
    {
        $meta = $proof->metadata ?? [];

        return self::normalizeVersion($proof->version ?: ($meta['version'] ?? $meta['proof_version'] ?? null)) ?? 'V1';
    }

    private static function number(string $version): int
    {
        return (int) substr($version, 1);
    }

    /* ---------------------------------------------------------------- deadlines */

    /** A date without a time means the end of that day, in the proof's own timezone. */
    public static function parseDeadline(?string $value, ?string $timezone): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return Carbon::createFromFormat('Y-m-d H:i:s', $value . ' 23:59:00', $timezone ?: self::DEFAULT_TIMEZONE)->utc();
        }

        return Carbon::parse($value)->utc();
    }

    /** Same, but keeps the exact deadline when the day was not changed in the form. */
    public static function editedDeadline(EcommerceOrderProof $proof, ?string $value): ?Carbon
    {
        if ($proof->expires_at && trim((string) $value) === self::deadlineDate($proof)) {
            return $proof->expires_at;
        }

        return self::parseDeadline($value, $proof->deadline_timezone);
    }

    public static function deadlineDate(EcommerceOrderProof $proof): ?string
    {
        return $proof->expires_at?->copy()->setTimezone($proof->deadline_timezone ?: self::DEFAULT_TIMEZONE)->format('Y-m-d');
    }

    /** A proof can only go to the customer with something to look at and time left to answer. */
    public static function assertSendable(EcommerceOrderProof $proof): void
    {
        if (! $proof->preview_url) {
            throw ValidationException::withMessages(['files' => 'Upload at least one proof file before sending this proof.']);
        }
        if ($proof->expires_at && $proof->expires_at->isPast()) {
            throw ValidationException::withMessages(['response_due_date' => 'The response due date has passed. Choose a new date before sending this proof.']);
        }
    }

    /* -------------------------------------------------------------------- edits */

    /**
     * Applies a Manage Proof save: version, kept files, new proof files and new gallery images.
     * When the version changes, new proof files replace the previous ones; otherwise they are added.
     *
     * @param array|null $keptFiles files still listed in the form (null = not sent, keep all)
     * @param UploadedFile[] $newFiles
     * @param UploadedFile[] $newPreviews
     */
    public function applyEdit(EcommerceOrderProof $proof, ?string $version, ?array $keptFiles, array $newFiles, array $newPreviews): void
    {
        $current = self::versionOf($proof);
        $next = self::normalizeVersion($version) ?? $current;
        $versionChanged = $next !== $current;

        $before = $this->currentUploads($proof);
        $uploads = $before;
        if ($keptFiles !== null) {
            $keptPaths = array_filter(array_map(fn ($f) => is_array($f) ? self::relativePath($f['path'] ?? $f['url'] ?? null) : null, $keptFiles));
            $uploads = array_values(array_filter($uploads, fn ($u) => in_array(self::relativePath($u['path'] ?? null), $keptPaths, true)));
        }

        $added = array_map(fn (UploadedFile $f) => $this->storeUpload($f, 'order-proofs/uploads'), array_values($newFiles));
        if ($added) {
            $uploads = array_merge($added, $versionChanged ? [] : $uploads);
            foreach ($uploads as $i => $u) {
                $uploads[$i]['primary'] = $i === 0;
            }
        } elseif ($uploads && ! collect($uploads)->contains('primary', true)) {
            $uploads[0]['primary'] = true;
        }

        $details = $proof->details ?? [];
        if ($versionChanged) {
            $details['version_history'] = $this->withHistory($proof, $before);
            $this->clearDecision($proof);
        }

        $mockups = (array) ($details['mockups'] ?? []);
        foreach (array_values($newPreviews) as $file) {
            $row = $this->storeUpload($file, 'order-proofs/mockups');
            unset($row['view_option'], $row['primary']);
            $mockups[] = $row + ['title' => mb_substr(pathinfo($row['name'], PATHINFO_FILENAME), 0, 120)];
        }

        $details['uploads'] = $uploads;
        $details['mockups'] = $mockups;
        $proof->version = $next;
        $proof->details = $details;
        $proof->metadata = array_merge($proof->metadata ?? [], [
            'version' => $next,
            'proof_version' => $next,
            'files' => array_map(fn ($u) => [
                'id' => $u['id'] ?? null,
                'name' => $u['name'] ?? basename((string) ($u['path'] ?? '')),
                'size' => is_numeric($u['size'] ?? null) ? app(OrderProofBuilderService::class)->humanSize((int) $u['size']) : (string) ($u['size'] ?? ''),
                'path' => $u['path'] ?? null,
                'uploaded_at' => $u['uploaded_at'] ?? null,
            ], $uploads),
            'preview_images' => $this->previewImages($proof, $uploads, $mockups),
        ]);

        if ($uploads !== $before) {
            $primary = collect($uploads)->firstWhere('primary', true);
            $firstImage = collect($uploads)->first(fn ($u) => self::isImagePath($u['path'] ?? null));
            $proof->file_path = (string) ($primary['path'] ?? '');
            $proof->preview_file_path = ($firstImage ?? $primary)['path'] ?? null;
        }
    }

    /** Gallery images: proof images + mockups. Older proofs keep the previews they were saved with. */
    private function previewImages(EcommerceOrderProof $proof, array $uploads, array $mockups): array
    {
        $images = array_values(array_map(fn ($f) => [
            'id' => $f['id'] ?? null,
            'label' => $f['title'] ?? pathinfo((string) ($f['name'] ?? 'Preview'), PATHINFO_FILENAME),
            'path' => $f['path'],
        ], array_filter(array_merge($uploads, $mockups), fn ($f) => self::isImagePath($f['path'] ?? null))));

        return $images ?: array_values((array) (($proof->metadata ?? [])['preview_images'] ?? []));
    }

    /* ------------------------------------------------------------- new versions */

    /**
     * The sent proof this "Add Order Proof" draft is a new version of: same order and items, lower
     * version, not approved. Matches by name, else the only proof the customer asked to change.
     * Null when the draft is a proof of its own.
     */
    public function previousVersion(EcommerceOrderProof $draft): ?EcommerceOrderProof
    {
        $items = (array) (($draft->details ?? [])['item_ids'] ?? []);
        $alreadySeen = ! empty(($draft->metadata ?? [])['sent_at']) || $draft->reviewed_at
            || $draft->comments()->where('author_type', 'customer')->exists();
        if (! $items || $alreadySeen) {
            return null;
        }

        $version = self::number(self::versionOf($draft));
        $candidates = EcommerceOrderProof::where('order_id', $draft->order_id)
            ->where('id', '!=', $draft->id)
            ->whereNotIn('status', ['draft', 'pending', 'approved'])
            ->latest('id')
            ->get()
            ->filter(function (EcommerceOrderProof $p) use ($items, $version) {
                $theirs = (array) (($p->details ?? [])['item_ids'] ?? []);

                return self::number(self::versionOf($p)) < $version && (! $theirs || array_intersect($items, $theirs));
            })
            ->values();

        $name = fn ($p) => mb_strtolower(trim((string) $p->title));
        if ($sameName = $candidates->first(fn ($p) => $name($p) === $name($draft))) {
            return $sameName;
        }
        $waiting = $candidates->whereIn('status', ['revision_requested', 'rejected'])->values();

        return $waiting->count() === 1 ? $waiting[0] : null;
    }

    /**
     * Called when a proof is sent. A draft that is a new version of a sent proof is moved onto that
     * proof, which keeps its ID, conversation and revision count. Returns the proof the customer sees.
     */
    public function mergeIntoPrevious(EcommerceOrderProof $draft): EcommerceOrderProof
    {
        $target = $this->previousVersion($draft);
        if (! $target) {
            return $draft;
        }

        return DB::transaction(function () use ($draft, $target) {
            $history = $this->withHistory($target, $this->currentUploads($target));
            $this->clearDecision($target);
            $target->fill([
                'proof_type' => $draft->proof_type,
                'title' => $draft->title,
                'version' => self::versionOf($draft),
                'revision_limit' => $draft->revision_limit ?? $target->revision_limit,
                'file_path' => $draft->file_path,
                'preview_file_path' => $draft->preview_file_path,
                'expires_at' => $draft->expires_at,
                'deadline_timezone' => $draft->deadline_timezone,
                // New Proof has no reply setting, so the earlier version's setting stays.
                'metadata' => array_merge(['allow_customer_reply' => self::repliesAllowed($target)], $draft->metadata ?? []),
                'details' => array_merge($draft->details ?? [], ['version_history' => $history]),
            ])->save();
            $draft->comments()->update(['proof_id' => $target->id]);
            $draft->deleteQuietly();

            return $target->load('order');
        });
    }

    private function clearDecision(EcommerceOrderProof $proof): void
    {
        $meta = $proof->metadata ?? [];
        unset($meta['checklist_confirmation']);
        $proof->fill(['metadata' => $meta, 'approved_at' => null, 'rejected_at' => null, 'reviewed_at' => null, 'rejection_reason' => null]);
    }

    /** Version history with the proof's current version added. */
    private function withHistory(EcommerceOrderProof $proof, array $uploads): array
    {
        $details = $proof->details ?? [];
        $history = (array) ($details['version_history'] ?? []);
        $history[] = [
            'version' => self::versionOf($proof),
            'replaced_at' => now()->toIso8601String(),
            'uploads' => $uploads,
            'mockups' => (array) ($details['mockups'] ?? []),
            'deliverables' => (array) ($details['deliverables'] ?? []),
        ];

        return $history;
    }

    /* -------------------------------------------------------------------- files */

    /** Proof files in the builder's shape, also for older proofs that only have `metadata.files`. */
    private function currentUploads(EcommerceOrderProof $proof): array
    {
        $details = $proof->details ?? [];
        if (array_key_exists('uploads', $details)) {
            return array_values((array) $details['uploads']);
        }
        $files = array_values(array_filter(
            (array) (($proof->metadata ?? [])['files'] ?? []),
            fn ($f) => is_array($f) && self::relativePath($f['path'] ?? $f['url'] ?? null)
        ));
        if (! $files && $proof->file_url) {
            $files = [['name' => basename((string) $proof->file_path), 'path' => $proof->file_path]];
        }

        return array_map(fn ($f, $i) => [
            'id' => (string) ($f['id'] ?? Str::uuid()),
            'name' => $f['name'] ?? basename((string) ($f['path'] ?? $f['url'])),
            'path' => self::relativePath($f['path'] ?? $f['url']),
            'size' => $f['size_bytes'] ?? ($f['size'] ?? null),
            'view_option' => 'Normal View',
            'primary' => $i === 0,
            'uploaded_at' => $f['uploaded_at'] ?? null,
        ], $files, array_keys($files));
    }

    private function storeUpload(UploadedFile $file, string $dir): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            throw ValidationException::withMessages(['uploaded_files' => $file->getClientOriginalName() . ' must be a JPG, PNG, WEBP or PDF file.']);
        }
        $name = strtolower($file->getClientOriginalName());

        return [
            'id' => (string) Str::uuid(),
            'name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'path' => $file->storeAs($dir, Str::random(40) . '.' . $ext, 'public'),
            'size' => (int) $file->getSize(),
            'mime' => $file->getMimeType() ?: $file->getClientMimeType(),
            'view_option' => match (true) {
                str_contains($name, 'stitch') => 'Stitch View',
                (bool) preg_match('/(^|[^a-z0-9])3d([^a-z0-9]|$)/', $name) => '3D View',
                str_contains($name, 'hoop') => 'Hoop View',
                default => 'Normal View',
            },
            'primary' => false,
            'uploaded_at' => now()->toIso8601String(),
        ];
    }

    /** Storage path without host or "/storage/", so the same file always compares equal. */
    private static function relativePath(?string $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return null;
        }
        $pos = strrpos($path, '/storage/');

        return ltrim($pos !== false ? substr($path, $pos + 9) : preg_replace('#^storage/#', '', ltrim($path, '/')), '/');
    }

    private static function isImagePath(?string $path): bool
    {
        return (bool) preg_match('/\.(png|jpe?g|webp|gif)$/i', (string) $path);
    }
}
