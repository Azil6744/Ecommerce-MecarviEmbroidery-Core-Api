<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractContact extends Model
{
    protected $guarded = [];

    protected $casts = ['contacted_on' => 'date', 'next_follow_up' => 'date'];
}
