<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceReplacementMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'replacement_id',
        'sender_id',
        'sender_role',
        'is_internal',
        'message',
        'attachments',
    ];

    protected $casts = [
        'is_internal' => 'boolean',
        'attachments' => 'array',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Replacement messages cannot be deleted.'));
    }

    public function replacement()
    {
        return $this->belongsTo(EcommerceReplacement::class, 'replacement_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
