<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceConversationMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'sender_type',
        'message',
        'attachment_path',
        'attachment_name',
        'read_at',
        'attachments',
    ];

    /** A new or edited message bumps the conversation's updated_at, which the live "sync" check watches. */
    protected $touches = ['conversation'];

    protected $casts = [
        'read_at' => 'datetime',
        'attachments' => 'array',
    ];

    public function conversation()
    {
        return $this->belongsTo(EcommerceConversation::class, 'conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
