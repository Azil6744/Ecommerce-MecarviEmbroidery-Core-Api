<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who / where an entry of a return's activity log came from (Return Activity Log popup,
 * user mockup 2026-12-07): actor role, IP, device and browser read from the request.
 */
class ReturnAuditContext
{
    /** Fields merged into every audit_log entry. */
    public static function fields(?Request $request = null, string $fallbackRole = 'Admin'): array
    {
        $request = $request ?: request();
        $user = $request?->user();
        $agent = (string) ($request?->userAgent() ?? '');

        return [
            'actor_role' => $user ? self::role($user, $fallbackRole) : $fallbackRole,
            'ip' => $request?->ip(),
            'device' => self::device($agent),
            'browser' => self::browser($agent),
        ];
    }

    /** Entry made by the system itself (notifications, labels, completion). */
    public static function system(string $action, array $details = []): array
    {
        return [
            'action' => $action,
            'actor_id' => null,
            'actor_name' => 'System',
            'actor_role' => 'System',
            'timestamp' => now()->toIso8601String(),
            'ip' => request()?->server('SERVER_ADDR') ?: '127.0.0.1',
            'device' => PHP_OS_FAMILY . ' (Server)',
            'browser' => 'N/A (System)',
            'details' => $details,
        ];
    }

    public static function role($user, string $fallback): string
    {
        if ($fallback === 'Customer') return 'Customer';
        $role = strtolower((string) ($user->role ?? ''));
        if (str_contains($role, 'warehouse')) return 'Warehouse';
        if (str_contains($role, 'finance') || str_contains($role, 'account')) return 'Finance';
        if (str_contains($role, 'support')) return 'Support';

        return 'Admin';
    }

    public static function device(string $ua): string
    {
        if ($ua === '') return 'Unknown';
        $kind = preg_match('/iPad|Tablet/i', $ua) ? 'Tablet' : (preg_match('/Mobile|iPhone|Android.+Mobile/i', $ua) ? 'Mobile' : null);
        if (preg_match('/Windows NT 10/i', $ua)) $os = 'Windows';
        elseif (preg_match('/Windows/i', $ua)) $os = 'Windows';
        elseif (preg_match('/iPhone|iPad/i', $ua)) $os = 'iOS';
        elseif (preg_match('/Mac OS X ([\d_]+)/i', $ua, $m)) $os = 'macOS ' . str_replace('_', '.', implode('.', array_slice(explode('_', $m[1]), 0, 2)));
        elseif (preg_match('/Android ([\d.]+)/i', $ua, $m)) $os = 'Android ' . $m[1];
        elseif (preg_match('/Android/i', $ua)) $os = 'Android';
        elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';
        else $os = 'Other';

        if (! $kind) {
            $kind = $os === 'Linux' || $os === 'Other' ? 'Desktop' : (str_starts_with($os, 'macOS') ? 'Laptop' : 'Desktop');
        }

        return "{$os} ({$kind})";
    }

    public static function browser(string $ua): string
    {
        $map = [
            'Edge' => '/Edg(?:e|A|iOS)?\/([\d]+(?:\.\d)?)/',
            'Opera' => '/OPR\/([\d]+(?:\.\d)?)/',
            'Firefox' => '/Firefox\/([\d]+(?:\.\d)?)/',
            'Chrome' => '/(?:Chrome|CriOS)\/([\d]+(?:\.\d)?)/',
            'Safari' => '/Version\/([\d]+(?:\.\d)?).*Safari/',
        ];
        foreach ($map as $name => $re) {
            if (preg_match($re, $ua, $m)) {
                return "{$name} {$m[1]}";
            }
        }

        return $ua === '' ? 'Unknown' : 'Other';
    }
}
