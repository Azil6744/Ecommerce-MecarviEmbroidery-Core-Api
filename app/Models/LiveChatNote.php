<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Internal admin note on a chat. Never sent to the customer. */
class LiveChatNote extends Model
{
    protected $guarded = ['id'];
}
