<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Log of transcripts emailed from the Email Transcript popup. */
class LiveChatTranscript extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['with_pdf' => 'boolean'];
}
