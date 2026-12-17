<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Internal admin note on a Messages conversation (also records assignments and transfers). Never shown to customers. */
class EcommerceConversationNote extends Model
{
    protected $fillable = [
        'conversation_id',
        'author_id',
        'author_name',
        'type',
        'note',
    ];

    protected $touches = ['conversation'];

    public function conversation()
    {
        return $this->belongsTo(EcommerceConversation::class, 'conversation_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
