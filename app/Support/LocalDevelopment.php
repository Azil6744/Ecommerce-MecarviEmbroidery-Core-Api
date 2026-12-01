<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides whether the local shortcuts may be used: signing in as the development admin,
 * skipping the PIN, and accepting unsigned Stripe messages.
 *
 * APP_ENV=local alone is not enough: if that value ever reaches a real server, every visitor
 * could use them. The request must also come from this computer. TrustProxies accepts any
 * forwarded header, so $request->ip() and getHost() can be faked and are not used here.
 */
class LocalDevelopment
{
    private const LOOPBACK = ['127.0.0.0/8', '::1'];

    /** Headers a proxy adds; behind a proxy the connection itself always looks local. */
    private const CLIENT_IP_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'True-Client-IP', 'X-Client-IP'];

    private const HOST_HEADERS = ['Host', 'X-Forwarded-Host', 'Origin', 'Referer'];

    public static function allows(Request $request): bool
    {
        if (! app()->environment('local') && config('app.env') !== 'local') {
            return false;
        }

        // The site's own address must be this computer, not a public domain.
        if (! self::isLocalHost((string) config('app.url'))) {
            return false;
        }

        // Also refuses when there is no address at all.
        if (! self::isLocalIp((string) $request->server('REMOTE_ADDR'))) {
            return false;
        }

        foreach (self::CLIENT_IP_HEADERS as $header) {
            foreach ($request->headers->all($header) as $line) {
                foreach (explode(',', (string) $line) as $ip) {
                    if (! self::isLocalIp($ip)) {
                        return false;
                    }
                }
            }
        }

        if ($request->headers->has('Forwarded')) {
            return false;
        }

        foreach (self::HOST_HEADERS as $header) {
            foreach ($request->headers->all($header) as $line) {
                foreach (explode(',', (string) $line) as $host) {
                    if (! self::isLocalHost($host)) {
                        return false;
                    }
                    if ($header === 'Referer') {
                        break; // a path may contain commas
                    }
                }
            }
        }

        return true;
    }

    /** Same, and also inside automated tests (never for a web server set to APP_ENV=testing). */
    public static function allowsOrTesting(Request $request): bool
    {
        return self::allows($request) || (app()->environment('testing') && app()->runningInConsole());
    }

    private static function isLocalIp(string $ip): bool
    {
        $ip = trim($ip);
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }

        return filter_var($ip, FILTER_VALIDATE_IP) !== false && IpUtils::checkIp($ip, self::LOOPBACK);
    }

    private static function isLocalHost(string $value): bool
    {
        $value = trim($value);
        $host = parse_url(str_contains($value, '://') ? $value : 'http://' . $value, PHP_URL_HOST);
        if (! is_string($host)) {
            return false;
        }

        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost' || str_ends_with($host, '.localhost') || self::isLocalIp($host);
    }
}
