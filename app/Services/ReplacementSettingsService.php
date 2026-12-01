<?php

namespace App\Services;

use App\Models\EcommerceReplacementAuditLog;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Validation\Rule;

class ReplacementSettingsService
{
    public static function defaults(): array
    {
        $reason = fn (string $label, bool $evidence = true) => [
            'label' => $label,
            'require_evidence' => $evidence,
            'shipping_responsibility' => 'company',
        ];

        return [
            'enabled' => true,
            'eligibility_window_days' => 30,
            'eligible_reasons' => [
                $reason('Defective item'),
                $reason('Item arrived damaged'),
                $reason('Wrong item received'),
                $reason('Wrong size received', false),
                $reason('Wrong color received', false),
                $reason('Embroidery error'),
                $reason('Incorrect logo/design embroidered'),
                $reason('Incorrect placement'),
                $reason('Incorrect spelling/text'),
                $reason('Item does not match approved proof'),
                $reason('Quality issue'),
            ],
            'require_evidence' => true,
            'max_evidence_files' => 5,
            'max_requests_per_account' => 5,
            'max_requests_period_days' => 90,
            'max_replacements_per_item' => 2,
            'high_value_threshold' => 250.00,
            'customer_response_deadline_days' => 7,
            'merchandise_return_deadline_days' => 14,
            'shipping_cost_responsibility' => 'company',
            'auto_expire_enabled' => true,
            'request_expiration_days' => 60,
            'abuse_flag_threshold_count' => 4,
            'abuse_flag_period_days' => 60,
        ];
    }

    /** Validation rules for the admin settings form. Every field is optional; what is sent must be valid. */
    public static function rules(): array
    {
        $days = ['sometimes', 'integer', 'min:1', 'max:3650'];

        return [
            'enabled' => ['sometimes', 'boolean'],
            'eligibility_window_days' => $days,
            'eligible_reasons' => ['sometimes', 'array', 'min:1', 'max:50'],
            'eligible_reasons.*.label' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'eligible_reasons.*.require_evidence' => ['sometimes', 'boolean'],
            'eligible_reasons.*.shipping_responsibility' => ['sometimes', Rule::in(['company', 'customer'])],
            'require_evidence' => ['sometimes', 'boolean'],
            'max_evidence_files' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'max_requests_per_account' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'max_requests_period_days' => $days,
            'max_replacements_per_item' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'high_value_threshold' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'customer_response_deadline_days' => $days,
            'merchandise_return_deadline_days' => $days,
            'shipping_cost_responsibility' => ['sometimes', Rule::in(['company', 'customer', 'reason_based'])],
            'auto_expire_enabled' => ['sometimes', 'boolean'],
            'request_expiration_days' => $days,
            'abuse_flag_threshold_count' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'abuse_flag_period_days' => $days,
        ];
    }

    public static function get(): array
    {
        $defaults = self::defaults();

        try {
            $saved = SiteSetting::query()->first()?->replacement_settings;
            if (is_string($saved)) {
                $saved = json_decode($saved, true);
            }
            if (is_array($saved) && ! empty($saved)) {
                return array_merge($defaults, array_intersect_key($saved, $defaults));
            }
        } catch (\Throwable $e) {
            // Fall back to defaults if table/column is unavailable
        }

        return $defaults;
    }

    public static function save(array $input, ?User $actor = null): array
    {
        $before = self::get();
        $merged = array_merge($before, array_intersect_key($input, self::defaults()));

        $site = SiteSetting::query()->first();
        if (! $site) {
            SiteSetting::create(['replacement_settings' => $merged]);
        } else {
            $site->update(['replacement_settings' => $merged]);
        }

        $changed = array_filter($merged, fn ($v, $k) => $v != ($before[$k] ?? null), ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            EcommerceReplacementAuditLog::create([
                'actor_id' => $actor?->id,
                'actor_role' => $actor?->role ?? 'system',
                'action' => 'settings_updated',
                'old_values' => array_intersect_key($before, $changed),
                'new_values' => $changed,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        }

        return $merged;
    }

    /** The configured entry for a reason, or null when the reason is not eligible. */
    public static function findReason(string $reason): ?array
    {
        $normalized = strtolower(trim($reason));
        if ($normalized === '') {
            return null;
        }
        foreach (self::get()['eligible_reasons'] ?? [] as $r) {
            $entry = is_array($r) ? $r : ['label' => (string) $r];
            if (strtolower(trim((string) ($entry['label'] ?? ''))) === $normalized) {
                return $entry;
            }
        }

        return null;
    }

    public static function isReasonEligible(string $reason): bool
    {
        return self::findReason($reason) !== null;
    }

    /** The global switch turns evidence off entirely; when it is on, each reason decides. */
    public static function requiresEvidenceForReason(string $reason): bool
    {
        if (empty(self::get()['require_evidence'])) {
            return false;
        }

        return (bool) (self::findReason($reason)['require_evidence'] ?? true);
    }

    /** Who pays to ship the replacement: "company" or "customer". */
    public static function shippingResponsibilityFor(string $reason): string
    {
        $mode = self::get()['shipping_cost_responsibility'] ?? 'company';
        if ($mode === 'reason_based') {
            $mode = self::findReason($reason)['shipping_responsibility'] ?? 'company';
        }

        return $mode === 'customer' ? 'customer' : 'company';
    }
}
