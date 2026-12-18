<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One website chat. Status: waiting (customer is waiting for a reply), active (agent replied), resolved (ended). */
class LiveChatConversation extends Model
{
    public const STATUSES = ['waiting', 'active', 'resolved'];

    /** The widget pings while it is open; a visitor seen within this many seconds counts as online. */
    public const ONLINE_SECONDS = 90;

    protected $guarded = ['id'];

    protected $hidden = ['visitor_token'];

    protected $casts = [
        'last_message_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'visitor_typing_at' => 'datetime',
        'agent_typing_at' => 'datetime',
        'ended_at' => 'datetime',
        'unread_count' => 'integer',
        'rated_at' => 'datetime',
        'assigned_at' => 'datetime',
        'is_offline' => 'boolean',
        'rating' => 'integer',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(LiveChatMessage::class, 'conversation_id')->orderBy('id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(LiveChatNote::class, 'conversation_id')->orderByDesc('id');
    }

    public function bans(): HasMany
    {
        return $this->hasMany(LiveChatBan::class, 'conversation_id');
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }
}
