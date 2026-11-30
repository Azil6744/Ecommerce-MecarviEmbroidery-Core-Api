<?php

namespace App\Services;

use App\Models\SiteSetting;

class ReplacementSettingsService
{
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'eligibility_window_days' => 30,
            'eligible_reasons' => [
                ['label' => 'Wrong size ordered', 'require_evidence' => false],
                ['label' => 'Defective item', 'require_evidence' => true],
                ['label' => 'Item arrived damaged', 'require_evidence' => true],
                ['label' => 'Embroidery error', 'require_evidence' => true],
                ['label' => 'Incorrect logo/design embroidered', 'require_evidence' => true],
                ['label' => 'Incorrect placement', 'require_evidence' => true],
                ['label' => 'Incorrect spelling/text', 'require_evidence' => true],
                ['label' => 'Item does not match approved proof', 'require_evidence' => true],
                ['label' => 'Wrong item received', 'require_evidence' => true],
                ['label' => 'Color not as expected', 'require_evidence' => false],
                ['label' => 'Quality issue', 'require_evidence' => true],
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
            'abuse_flag_threshold_count' => 4,
            'abuse_flag_period_days' => 60,
        ];
    }

    public static function get(): array
    {
        $defaults = self::defaults();

        try {
            $site = SiteSetting::query()->first();
            $saved = $site?->replacement_settings;
            if (is_string($saved)) {
                $saved = json_decode($saved, true);
            }
            if (is_array($saved) && ! empty($saved)) {
                return array_merge($defaults, $saved);
            }
        } catch (\Throwable $e) {
            // Fall back to defaults if table/column is unavailable
        }

        return $defaults;
    }

    public static function save(array $input): array
    {
        $merged = array_merge(self::get(), $input);

        $site = SiteSetting::query()->first();
        if (! $site) {
            $site = SiteSetting::create(['replacement_settings' => $merged]);
        } else {
            $site->update(['replacement_settings' => $merged]);
        }

        return $merged;
    }

    public static function eligibleReasonLabels(): array
    {
        $reasons = self::get()['eligible_reasons'] ?? [];
        $labels = [];
        foreach ($reasons as $r) {
            if (is_string($r)) {
                $labels[] = $r;
            } elseif (is_array($r) && ! empty($r['label'])) {
                $labels[] = (string) $r['label'];
            }
        }

        return $labels;
    }

    public static function isReasonEligible(string $reason): bool
    {
        $normalized = strtolower(trim($reason));
        if ($normalized === '') {
            return false;
        }

        foreach (self::eligibleReasonLabels() as $label) {
            if (strtolower(trim($label)) === $normalized) {
                return true;
            }
        }

        return false;
    }

    public static function requiresEvidenceForReason(string $reason): bool
    {
        $settings = self::get();
        $normalized = strtolower(trim($reason));

        foreach ($settings['eligible_reasons'] ?? [] as $r) {
            if (is_array($r) && strtolower(trim((string) ($r['label'] ?? ''))) === $normalized) {
                return (bool) ($r['require_evidence'] ?? $settings['require_evidence'] ?? true);
            }
        }

        return (bool) ($settings['require_evidence'] ?? true);
    }
}
