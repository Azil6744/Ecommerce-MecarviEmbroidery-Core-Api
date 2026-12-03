<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceOrderProofComment extends Model
{
    use HasFactory;

    protected $fillable = [
        'proof_id',
        'user_id',
        'author_type',
        'comment',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function proof()
    {
        return $this->belongsTo(EcommerceOrderProof::class, 'proof_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::created(function (self $comment) {
            $order = $comment->proof?->order;
            $from = strtolower((string) $comment->author_type) === 'customer' ? 'customer' : 'staff';
            $order?->logActivity('proof_comment', 'Proof Comment Added', ucfirst($from) . ' on "' . ($comment->proof->title ?: 'proof') . '": ' . \Illuminate\Support\Str::limit((string) $comment->comment, 300));
        });
    }
}
