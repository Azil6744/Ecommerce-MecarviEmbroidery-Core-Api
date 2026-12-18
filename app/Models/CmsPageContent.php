<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmsPageContent extends Model
{
    public const PAGE_KEYS = [
        'about-us',
        'contact-us',
        'careers',
        'scholarships',
        'sponsorships',
        'financing',
        'corporate-account',
        'custom-solutions',
        'product-detail-footer',
        'loyalty-rewards',
        'gift-cards',
    ];

    protected $fillable = ['page_key', 'content', 'updated_by'];

    protected $casts = [
        'content' => 'array',
    ];
}
