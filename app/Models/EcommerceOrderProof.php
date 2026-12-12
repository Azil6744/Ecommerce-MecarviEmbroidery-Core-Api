<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceOrderProof extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'reference_code',
        'proof_type',
        'title',
        'version',
        'revision_limit',
        'file_path',
        'preview_file_path',
        'status',
        'expires_at',
        'deadline_timezone',
        'approved_at',
        'rejected_at',
        'reviewed_at',
        'rejection_reason',
        'metadata',
        'details',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'metadata' => 'array',
        'details' => 'array',
        'revision_limit' => 'integer',
    ];

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }

    public function comments()
    {
        return $this->hasMany(EcommerceOrderProofComment::class, 'proof_id')->latest();
    }

    public function getFileUrlAttribute(): ?string
    {
        return self::isPlaceholderPath($this->file_path) ? null : self::normalizeStorageUrl($this->file_path);
    }

    public function getPreviewUrlAttribute(): ?string
    {
        $path = $this->preview_file_path ?: $this->file_path;

        return self::isPlaceholderPath($path) ? null : self::normalizeStorageUrl($path);
    }

    /** Older proofs saved without a file got a "proofs/sample-proof-…" path to a file that was never stored. */
    private static function isPlaceholderPath(?string $path): bool
    {
        $pos = strpos((string) $path, 'proofs/sample-proof-');

        return $pos !== false && ! \Illuminate\Support\Facades\Storage::disk('public')->exists(substr((string) $path, $pos));
    }

    public static function normalizeStorageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $trimmed = trim($path);
        if ($trimmed === '' || str_starts_with($trimmed, 'blob:')) {
            return null;
        }

        if (str_starts_with($trimmed, 'data:')) {
            return $trimmed;
        }

        // Collapse accidental /storage/storage/ prefixes
        $collapsed = preg_replace('#/storage(/storage)+/#', '/storage/', $trimmed) ?? $trimmed;

        // Re-resolve any /storage/... URL (including stale http:// or localhost URLs) against the current host/scheme
        $storagePos = strpos($collapsed, '/storage/');
        if ($storagePos !== false) {
            $relative = ltrim(substr($collapsed, $storagePos + strlen('/storage/')), '/');
            return self::buildPublicStorageUrl($relative);
        }

        if (str_starts_with($collapsed, 'http://') || str_starts_with($collapsed, 'https://')) {
            return $collapsed;
        }

        $clean = ltrim($collapsed, '/');
        if (str_starts_with($clean, 'storage/')) {
            $clean = ltrim(substr($clean, strlen('storage/')), '/');
        }

        return self::buildPublicStorageUrl($clean);
    }

    private static function buildPublicStorageUrl(string $relativePath): string
    {
        $clean = ltrim($relativePath, '/');
        if (app()->runningInConsole() === false && request()) {
            return rtrim(request()->getSchemeAndHttpHost(), '/') . '/storage/' . $clean;
        }

        return asset('storage/' . $clean);
    }

    protected static function booted(): void
    {
        // Proofs sent for approval are logged where they are sent; drafts and deletions are logged here.
        static::created(function (self $proof) {
            if (strtolower((string) $proof->status) === 'draft' && $proof->order) {
                $proof->order->recordProofEvent($proof, 'proof_created', 'Order Proof Created (Draft)', $proof->title);
            }
        });
        static::deleted(function (self $proof) {
            $proof->order?->logActivity('proof_deleted', 'Order Proof Deleted', $proof->title, true);
        });
    }
}
