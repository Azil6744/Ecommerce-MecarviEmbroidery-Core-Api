<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractNote extends Model
{
    protected $guarded = [];

    protected $casts = ['attachments' => 'array'];
}
