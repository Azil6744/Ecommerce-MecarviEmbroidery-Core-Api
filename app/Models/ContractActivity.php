<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractActivity extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['system' => 'boolean', 'meta' => 'array', 'created_at' => 'datetime'];
}
