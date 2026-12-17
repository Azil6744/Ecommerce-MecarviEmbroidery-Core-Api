<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LiveChatQuickReplyCategory extends Model
{
    protected $guarded = ['id'];

    public function replies()
    {
        return $this->hasMany(LiveChatQuickReply::class, 'category_id')->orderBy('sort_order')->orderBy('id');
    }
}
