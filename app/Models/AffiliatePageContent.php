<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AffiliatePageContent extends Model
{
    use HasFactory;

    protected $fillable = [
        'backgrounds',
        'hero',
        'intro_strip',
        'earn_on_section',
        'earn_on_items',
        'how_it_works_section',
        'how_it_works_steps',
        'benefits_section',
        'benefits',
        'earnings_potential',
        'dashboard_preview',
        'grow_earnings',
        'resources_section',
        'resources',
        'bottom_cta',
    ];

    protected $casts = [
        'backgrounds' => 'array',
        'hero' => 'array',
        'intro_strip' => 'array',
        'earn_on_section' => 'array',
        'earn_on_items' => 'array',
        'how_it_works_section' => 'array',
        'how_it_works_steps' => 'array',
        'benefits_section' => 'array',
        'benefits' => 'array',
        'earnings_potential' => 'array',
        'dashboard_preview' => 'array',
        'grow_earnings' => 'array',
        'resources_section' => 'array',
        'resources' => 'array',
        'bottom_cta' => 'array',
    ];
}
