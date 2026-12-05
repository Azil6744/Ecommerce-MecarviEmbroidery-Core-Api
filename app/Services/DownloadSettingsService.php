<?php

namespace App\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Admin "Download Settings" popup. One source of truth for the admin
 * Downloads page and the user / business panel Downloads pages.
 */
class DownloadSettingsService
{
    private const CACHE_KEY = 'ecommerce_downloads_settings';

    public const DEFAULTS = [
        // Download Limits
        'max_downloads_limit' => 5,          // 0 = unlimited
        'max_file_size' => 100,
        'max_file_size_unit' => 'MB',        // MB | GB
        // Download File Expiry
        'download_expiry' => 30,             // days, 0 = never expires
        'auto_remove_expired' => true,       // hide expired files from customers (file is kept)
        // Allowed File Types ("OTHER" = any extension not listed)
        'allowed_file_types' => ['PDF', 'JPG', 'PNG', 'ZIP', 'DOC', 'DOCX', 'OTHER'],
        // Notifications
        'notify_expiring' => true,
        'notify_expiring_days' => 3,
        'notify_limit_reached' => true,
        'notify_new_files' => true,
        // File Permissions
        'allow_preview' => true,
        'allow_print' => true,
        // Download Logs
        'enable_download_logs' => true,
    ];

    public static function get(): array
    {
        $stored = Cache::get(self::CACHE_KEY);

        if (! is_array($stored)) {
            $stored = [];
            try {
                if (Schema::hasColumn('site_settings', 'downloads_settings')) {
                    $raw = SiteSetting::query()->value('downloads_settings');
                    $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
                    $stored = is_array($decoded) ? $decoded : [];
                }
            } catch (\Throwable) {
            }
        }

        return self::normalize(array_merge(self::DEFAULTS, $stored));
    }

    public static function save(array $input): array
    {
        $merged = self::normalize(array_merge(self::get(), $input));

        try {
            if (Schema::hasColumn('site_settings', 'downloads_settings')) {
                $row = SiteSetting::query()->first() ?? new SiteSetting();
                $row->downloads_settings = json_encode($merged);
                $row->save();
            }
        } catch (\Throwable) {
        }

        Cache::forever(self::CACHE_KEY, $merged);

        return $merged;
    }

    private static function normalize(array $s): array
    {
        $limit = $s['max_downloads_limit'];
        $s['max_downloads_limit'] = ($limit === 'unlimited' || $limit === null || $limit === '') ? 0 : max(0, (int) $limit);
        $s['max_file_size'] = max(1, (int) $s['max_file_size']);
        $s['max_file_size_unit'] = strtoupper((string) $s['max_file_size_unit']) === 'GB' ? 'GB' : 'MB';
        $s['download_expiry'] = max(0, (int) $s['download_expiry']);
        $s['notify_expiring_days'] = max(1, (int) $s['notify_expiring_days']);

        $types = is_array($s['allowed_file_types']) ? $s['allowed_file_types'] : [];
        $s['allowed_file_types'] = array_values(array_unique(array_filter(array_map(
            fn ($t) => strtoupper(trim(ltrim((string) $t, '.'))),
            $types
        ))));

        foreach (['auto_remove_expired', 'notify_expiring', 'notify_limit_reached', 'notify_new_files', 'allow_preview', 'allow_print', 'enable_download_logs'] as $flag) {
            $s[$flag] = filter_var($s[$flag], FILTER_VALIDATE_BOOLEAN);
        }

        return $s;
    }

    public static function maxFileSizeKb(?array $s = null): int
    {
        $s ??= self::get();

        return $s['max_file_size'] * ($s['max_file_size_unit'] === 'GB' ? 1024 * 1024 : 1024);
    }

    /** True when an extension may be uploaded under the Allowed File Types setting. */
    public static function allowsExtension(string $ext, ?array $s = null): bool
    {
        $s ??= self::get();
        $ext = strtoupper($ext);
        $types = $s['allowed_file_types'];
        if ($ext === 'JPEG') {
            $ext = 'JPG';
        }

        return in_array($ext, $types, true) || in_array('OTHER', $types, true);
    }
}
