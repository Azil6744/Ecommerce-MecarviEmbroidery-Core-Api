<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A ban on the chat widget, matched by the visitor's email, IP address or browser token. */
class LiveChatBan extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['expires_at' => 'datetime', 'lifted_at' => 'datetime'];

    public function scopeInForce(Builder $q): Builder
    {
        return $q->whereNull('lifted_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** The ban in force for this visitor, if any. */
    public static function findFor(?string $email, ?string $ip, ?string $token): ?self
    {
        $email = $email ? strtolower(trim($email)) : null;
        if (! $email && ! $ip && ! $token) {
            return null;
        }

        return static::query()->inForce()->where(function ($q) use ($email, $ip, $token) {
            if ($email) {
                $q->orWhereRaw('LOWER(visitor_email) = ?', [$email]);
            }
            if ($ip) {
                $q->orWhere('ip_address', $ip);
            }
            if ($token) {
                $q->orWhere('visitor_token', $token);
            }
        })->latest('id')->first();
    }
}
