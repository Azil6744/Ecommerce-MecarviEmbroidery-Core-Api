<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcommerceDownloadLog extends Model
{
    protected $table = 'ecommerce_download_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'download_id', 'customer_file_id', 'ip_address', 'location',
        'device_type', 'os', 'browser', 'user_agent',
    ];
}
