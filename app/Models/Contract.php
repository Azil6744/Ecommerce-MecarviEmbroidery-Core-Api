<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Admin Contracts module (user's mockups, 2026-12-14). Admin panel only. */
class Contract extends Model
{
    public const STATUSES = ['pending', 'active', 'expired', 'cancelled'];

    protected $guarded = [];

    protected $casts = [
        'value' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'renewal_option' => 'boolean',
        'notify_client' => 'boolean',
        'accepted_methods' => 'array',
        'provider' => 'array',
        'client' => 'array',
        'sections' => 'array',
        'signatures' => 'array',
    ];

    public function payments()
    {
        return $this->hasMany(ContractPayment::class)->orderBy('due_date')->orderBy('sort_order')->orderBy('id');
    }

    public function milestones()
    {
        return $this->hasMany(ContractMilestone::class)->orderBy('due_date')->orderBy('sort_order')->orderBy('id');
    }

    public function amendments()
    {
        return $this->hasMany(ContractAmendment::class)->orderByDesc('id');
    }

    public function documents()
    {
        return $this->hasMany(ContractDocument::class)->orderByDesc('is_current')->orderBy('id');
    }

    public function notes()
    {
        return $this->hasMany(ContractNote::class)->orderByDesc('id');
    }

    public function contacts()
    {
        return $this->hasMany(ContractContact::class)->orderByDesc('contacted_on')->orderByDesc('id');
    }

    public function activities()
    {
        return $this->hasMany(ContractActivity::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /** Adds one Activity Log entry. `$system` marks events nobody clicked (auto-expiry, generated files). */
    public function log(string $category, string $action, string $title, ?string $description = null, bool $system = false, array $meta = []): ContractActivity
    {
        $user = auth()->user();

        return $this->activities()->create([
            'category' => $category,
            'action' => $action,
            'title' => $title,
            'description' => $description,
            'system' => $system,
            'meta' => $meta ?: null,
            'user_id' => $system ? null : $user?->id,
            'user_name' => $system ? 'System' : ($user?->name ?: 'Admin'),
            'created_at' => now(),
        ]);
    }

    public function clientName(): string
    {
        return trim((string) ($this->client['company'] ?? '')) ?: (trim((string) ($this->client['contact'] ?? '')) ?: '—');
    }
}
