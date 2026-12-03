<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of an order's activity log: a status change or anything else that happened to the order.
 * Written once; never edited or deleted. Lines marked internal are only shown to staff.
 */
class EcommerceOrderStatusEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'user_id',
        'actor_name',
        'actor_role',
        'status',
        'previous_status',
        'label',
        'note',
        'attachment_path',
        'attachment_name',
        'is_internal',
    ];

    protected $casts = ['is_internal' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (self $event) {
            if (! $event->actor_name && $event->user_id && ($user = User::find($event->user_id))) {
                $event->actor_name = $user->name ?: $user->email;
            }
            $event->actor_role ??= $event->user_id ? self::roleOf(User::find($event->user_id)) : 'System';
        });
        static::updating(fn () => throw new \LogicException('Order activity cannot be edited.'));
        static::deleting(fn () => throw new \LogicException('Order activity cannot be deleted.'));
    }

    /** Staff, Customer or System, as the activity log shows it. */
    public static function roleOf(?User $user): string
    {
        if (! $user) {
            return 'System';
        }
        try {
            $staff = in_array(strtolower((string) $user->role), ['super_admin', 'superadmin', 'admin', 'editor', 'staff', 'owner'], true)
                || $user->hasAnyRole(['super_admin', 'admin', 'editor', 'staff']);
        } catch (\Throwable $e) {
            $staff = in_array(strtolower((string) $user->role), ['super_admin', 'admin', 'editor', 'staff'], true);
        }

        return $staff ? 'Staff' : 'Customer';
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
