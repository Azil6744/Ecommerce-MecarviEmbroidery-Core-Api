<?php

namespace App\Services;

use App\Models\SiteSetting;
use Illuminate\Validation\Rule;

/** Return & refund settings, stored in site_settings.return_settings. */
class ReturnSettingsService
{
    /** Reasons that claim a fault, so photos prove it. */
    public const EVIDENCE_REASONS = [
        'item arrived damaged', 'wrong item received', 'embroidery error', 'incorrect logo/design',
        'incorrect logo/design embroidered', 'incorrect placement', 'incorrect spelling/text', 'product defect',
        'item does not match approved proof',
    ];

    public static function defaults(): array
    {
        return [
            'returnWindowDays' => 30,
            'allowStandardProductReturns' => true,
            'allowCustomizedProductReturns' => true,
            'allowedCustomizedReasons' => [],
            'requirePhotoEvidence' => true,
            'maxPhotoEvidenceCount' => 5,
            'returnShippingResponsibility' => 'Customer',
            'autoGenerateRmaNumber' => true,
            'rmaPrefix' => 'RMA-',
            'returnAddress' => [
                'name' => 'Mecarvi Embroidery Returns', 'street' => '1234 Embroidery Way, Suite 100',
                'city' => 'Atlanta', 'state' => 'GA', 'zip' => '30354', 'country' => 'United States',
            ],
            'customerReturnDeadlineDays' => 14,
            'refundShippingCharges' => false,
            'allowPartialRefunds' => true,
            'allowRefundWithoutReturn' => false,
            'allowReplacements' => true,
            'allowRemakes' => true,
            'requireInspectionBeforeRefund' => true,
            'highValueRefundThreshold' => 500,
        ];
    }

    public static function rules(): array
    {
        $bool = ['sometimes', 'boolean'];
        $days = ['sometimes', 'integer', 'min:1', 'max:3650'];

        return [
            'returnWindowDays' => $days,
            'allowStandardProductReturns' => $bool,
            'allowCustomizedProductReturns' => $bool,
            'allowedCustomizedReasons' => ['sometimes', 'array', 'max:50'],
            'allowedCustomizedReasons.*' => ['string', 'max:150'],
            'requirePhotoEvidence' => $bool,
            'maxPhotoEvidenceCount' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'returnShippingResponsibility' => ['sometimes', Rule::in(['Seller (Prepaid Label)', 'Customer', 'Split'])],
            'autoGenerateRmaNumber' => $bool,
            'rmaPrefix' => ['sometimes', 'string', 'max:20'],
            'returnAddress' => ['sometimes', 'array'],
            'returnAddress.*' => ['nullable', 'string', 'max:200'],
            'customerReturnDeadlineDays' => $days,
            'refundShippingCharges' => $bool,
            'allowPartialRefunds' => $bool,
            'allowRefundWithoutReturn' => $bool,
            'allowReplacements' => $bool,
            'allowRemakes' => $bool,
            'requireInspectionBeforeRefund' => $bool,
            'highValueRefundThreshold' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
        ];
    }

    public static function get(): array
    {
        $saved = SiteSetting::query()->first()?->return_settings;
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;

        return array_merge(self::defaults(), array_intersect_key(is_array($saved) ? $saved : [], self::defaults()));
    }

    public static function save(array $input): array
    {
        $merged = array_merge(self::get(), array_intersect_key($input, self::defaults()));
        // A refund is never paid before the item was inspected, whatever the form sends.
        $merged['requireInspectionBeforeRefund'] = true;
        $site = SiteSetting::query()->first() ?? SiteSetting::create([]);
        $site->forceFill(['return_settings' => $merged])->save();

        return $merged;
    }

    public static function address(): string
    {
        $a = (array) self::get()['returnAddress'];

        return implode("\n", array_filter([
            $a['name'] ?? '',
            $a['street'] ?? '',
            trim(($a['city'] ?? '') . ', ' . ($a['state'] ?? '') . ' ' . ($a['zip'] ?? '') . ', ' . ($a['country'] ?? ''), ', '),
        ]));
    }

    public static function isCustomized(array $options): bool
    {
        foreach (['logo_url', 'uploaded_logo_path', 'artwork', 'embroidery_type', 'custom_text', 'logo_coords'] as $key) {
            if (! empty($options[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Request a Return popup offers short reasons; each one stands for these admin reasons,
     * so photo rules and the customized-product reason list still apply to it.
     */
    public const REASON_ALIASES = [
        'wrong size' => ['wrong size received'],
        'wrong style/item' => ['wrong item received'],
        'wrong color' => ['wrong color received'],
        'defective / damaged' => ['item arrived damaged', 'product defect'],
        'quality issue' => ['product defect'],
        'production error' => [
            'embroidery error', 'incorrect logo/design', 'incorrect logo/design embroidered', 'incorrect placement',
            'incorrect spelling/text', 'item does not match approved proof',
        ],
    ];

    /** The reason itself (lower case) plus the admin reasons it stands for. */
    public static function reasonKeys(string $reason): array
    {
        $key = strtolower(trim($reason));

        return array_values(array_unique([$key, ...(self::REASON_ALIASES[$key] ?? [])]));
    }

    /** Whether a customized product may be returned for this reason under the admin's list. */
    public static function reasonAllowedForCustomized(string $reason, array $allowed): bool
    {
        $allowed = array_map(fn ($r) => strtolower(trim((string) $r)), $allowed);

        return ! $allowed || (bool) array_intersect(self::reasonKeys($reason), $allowed);
    }

    public static function needsEvidence(string $reason): bool
    {
        return (bool) self::get()['requirePhotoEvidence']
            && (bool) array_intersect(self::reasonKeys($reason), self::EVIDENCE_REASONS);
    }
}
