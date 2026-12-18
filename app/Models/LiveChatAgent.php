<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff member who answers website chats (Live Chat Settings > Manage Agents). Online = seen on the admin Live Chat page lately. */
class LiveChatAgent extends Model
{
    /** The admin Live Chat page polls every few seconds; an agent seen within this many seconds is online. */
    public const ONLINE_SECONDS = 60;

    protected $guarded = ['id'];

    protected $casts = [
        'enabled' => 'boolean',
        'last_seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOnline(): bool
    {
        return $this->enabled && $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }
}
