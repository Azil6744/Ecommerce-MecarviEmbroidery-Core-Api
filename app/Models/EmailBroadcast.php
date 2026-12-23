<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One announcement to all members of a program (loyalty, affiliate, membership plan). */
class EmailBroadcast extends Model
{
    protected $fillable = ['event_key', 'subject_key', 'payload', 'last_recipient_id', 'sent_count', 'status', 'send_after', 'finished_at'];

    protected $casts = ['payload' => 'array', 'send_after' => 'datetime', 'finished_at' => 'datetime'];
}
