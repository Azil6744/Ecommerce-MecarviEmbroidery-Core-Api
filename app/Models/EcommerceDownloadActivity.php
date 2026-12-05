<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcommerceDownloadActivity extends Model
{
    protected $table = 'ecommerce_download_activities';

    protected $fillable = [
        'user_id',
        'download_id',
        'view_count',
        'download_count',
        'print_count',
        'last_viewed_at',
        'last_downloaded_at',
        'last_printed_at',
    ];

    protected $casts = [
        'last_viewed_at' => 'datetime',
        'last_downloaded_at' => 'datetime',
        'last_printed_at' => 'datetime',
    ];
}
