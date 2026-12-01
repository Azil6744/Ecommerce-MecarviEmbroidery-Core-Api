<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceReplacementAuditLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'replacement_id',
        'actor_id',
        'actor_role',
        'action',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Audit entries cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('Audit entries cannot be deleted.'));
    }

    public function replacement()
    {
        return $this->belongsTo(EcommerceReplacement::class, 'replacement_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
