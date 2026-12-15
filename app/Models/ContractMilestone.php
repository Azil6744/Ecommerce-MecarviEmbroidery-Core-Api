<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractMilestone extends Model
{
    public const STATUSES = ['pending', 'in_progress', 'completed'];

    public const ICONS = ['rocket', 'layers', 'settings', 'search', 'package', 'truck', 'pencil', 'flag', 'check', 'file'];

    protected $guarded = [];

    protected $casts = ['due_date' => 'date', 'completed_at' => 'date'];
}
