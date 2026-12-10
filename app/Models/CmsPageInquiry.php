<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmsPageInquiry extends Model
{
    public const PAGE_KEYS = ['careers', 'contact-us'];

    public const STATUSES = ['new', 'in_progress', 'resolved'];

    protected $fillable = ['page_key', 'status', 'payload'];

    protected $casts = [
        'payload' => 'array',
    ];

    /** Shape the website/admin expect: the submitted fields plus id, status, createdAt. */
    public function toPublicArray(): array
    {
        $data = is_array($this->payload) ? $this->payload : [];
        $data['id'] = (string) $this->id;
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        $data['createdAt'] = optional($this->created_at)->toIso8601String();

        return $data;
    }
}
