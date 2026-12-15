<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractDocument extends Model
{
    protected $guarded = [];

    protected $casts = ['is_current' => 'boolean', 'generated' => 'boolean', 'size' => 'integer', 'pages' => 'integer'];

    /** Relative on purpose: the admin site serves /storage itself. */
    public function url(): string
    {
        return '/storage/' . ltrim($this->path, '/');
    }
}
