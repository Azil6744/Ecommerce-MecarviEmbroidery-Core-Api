<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class KnowledgeBaseBanner extends Model
{
    use HasFactory;

    protected $table = 'knowledge_base_banners';

    /** Page keys for the three public Knowledge Base pages. */
    public const PAGE_KEYS = ['hub', 'topics', 'article'];

    protected $fillable = [
        'page_key',
        'eyebrow',
        'title',
        'highlight',
        'description',
        'search_placeholder',
        'image_path',
        'features',
        'colors',
        'title_pink_words',
        'is_active',
    ];

    protected $casts = [
        'features' => 'array',
        'colors' => 'array',
        'title_pink_words' => 'array',
        'is_active' => 'boolean',
    ];

    /** image_path holds an uploaded file or the address of a photo from the CMS upload. */
    public function imageUrl(): ?string
    {
        if (!$this->image_path) {
            return null;
        }

        return $this->hasImageAddress() ? $this->image_path : Storage::disk('public')->url($this->image_path);
    }

    public function hasImageAddress(): bool
    {
        return str_starts_with((string) $this->image_path, '/') || str_starts_with((string) $this->image_path, 'http');
    }
}
