<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserLoginHistory;
use Illuminate\Http\Request;

/** Account and security emails. Codes, passwords and full card numbers are never put in them. */
class AccountEmails
{
    /** Events the sign-in services may ask this API to send. */
    public const FROM_SIGN_IN = [
        'account_registered', 'account_email_otp', 'account_closure_denied', 'account_closed', 'account_banned',
        'account_deactivated', 'account_reactivated', 'account_email_updated', 'account_phone_updated',
        'account_name_updated', 'account_business_name_updated', 'account_contact_person_updated', 'account_dob_updated',
        'account_password_reset_requested', 'account_password_changed', 'account_email_change_requested',
        'account_2fa_changed', 'account_2fa_enabled', 'account_2fa_disabled', 'account_2fa_reset', 'account_recovery_requested', 'account_recovery_completed',
        'account_suspicious_activity', 'account_locked', 'account_new_device',
    ];

    /** Date, time, IP address, device and browser of the action. */
    public static function context(?string $ip, ?string $userAgent): array
    {
        $ua = LoginHistoryRecorder::parseUserAgent((string) $userAgent);

        return array_filter([
            'date' => now()->format('M j, Y'),
            'time' => now()->format('g:i A T'),
            'ip_address' => $ip,
            'date_time' => \App\Support\EmailDesignData::moment(),
            'device' => $userAgent ? self::device($ua) : null,
            'browser' => $userAgent ? preg_replace('/^(Google|Microsoft) /', '', $ua['browser']) : null,
        ]);
    }

    /** "Android phone", "iPhone", "Windows computer". */
    private static function device(array $ua): string
    {
        $os = (string) $ua['os'];

        return match (true) {
            str_starts_with($os, 'iOS') => 'iPhone',
            str_starts_with($os, 'iPadOS') => 'iPad',
            str_starts_with($os, 'macOS') => 'Mac',
            str_starts_with($os, 'Android') => $ua['device_type'] === 'mobile' ? 'Android phone' : 'Android tablet',
            str_starts_with($os, 'Windows') => 'Windows computer',
            str_starts_with($os, 'Linux') => 'Linux computer',
            default => ['mobile' => 'Phone', 'tablet' => 'Tablet'][$ua['device_type']] ?? 'Computer',
        };
    }

    /** The same change can reach us from two services and is told once; another new value is another change. */
    public static function change(array $data): string
    {
        $new = array_intersect_key($data, array_flip(['new_name', 'new_phone', 'new_email', 'birthday']));

        return 'account' . preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(implode('|', $new)));
    }

    public static function send(string $event, ?User $user, array $data = [], ?Request $request = null, ?string $to = null): void
    {
        if (! $user && ! $to) {
            return;
        }
        EmailNotificationService::queue($event, $data + [
            'customer_name' => $user?->name,
        ] + ($request ? self::context($request->ip(), $request->userAgent()) : []), $to ?: $user->email, ['dedupe' => self::change($data)] + ($to && $user ? [
            'audience' => EmailNotificationService::audienceFor($user),
        ] : []));
    }

    /** The email address changed: the old and the new address both get the message. */
    public static function emailChanged(User $user, string $old, ?Request $request = null): void
    {
        foreach (array_unique([strtolower($old), strtolower((string) $user->email)]) as $address) {
            self::send('account_email_updated', $user, ['old_email' => $old, 'new_email' => (string) $user->email], $request, $address);
        }
    }

    /** One email per kind of detail that was changed, from the values before and after. */
    public static function profileChanged(User $user, array $before, ?Request $request = null): void
    {
        $changed = fn (string $f) => array_key_exists($f, $before) && trim((string) $before[$f]) !== trim((string) $user->{$f});
        $business = LoyaltyService::isBusinessUser($user);

        if ($changed('email') && filled($before['email'])) {
            self::emailChanged($user, (string) $before['email'], $request);
        }
        if ($changed('phone')) {
            self::send('account_phone_updated', $user, ['old_phone' => $before['phone'] ?: 'None', 'new_phone' => $user->phone ?: 'Removed'], $request);
        }
        if ($changed('business_name')) {
            self::send('account_business_name_updated', $user, ['old_name' => $before['business_name'] ?: 'None', 'new_name' => $user->business_name ?: 'Removed'], $request);
        }
        if ($changed('name')) {
            self::send($business && filled($user->business_name) ? 'account_contact_person_updated' : 'account_name_updated', $user, ['old_name' => $before['name'], 'new_name' => $user->name], $request);
        }
        $day = fn ($v) => blank($v) ? '' : substr((string) $v, 0, 10);
        if (array_key_exists('dob', $before) && $day($before['dob']) !== $day($user->dob) && filled($user->dob)) {
            self::send('account_dob_updated', $user, ['birthday_action' => filled($before['dob']) ? 'updated' : 'added'], $request);
        }
    }

    public static function statusChanged(User $user, string $from, string $to, ?string $reason = null): void
    {
        if ($from === $to) {
            return;
        }
        $event = ['banned' => 'account_banned', 'deactivated' => 'account_deactivated', 'active' => 'account_reactivated'][$to] ?? null;
        if ($event) {
            self::send($event, $user, ['reason' => $reason]);
        }
    }

    /** A sign-in from a browser and system this account has not used before (never for the first sign-in). */
    public static function signedIn(User $user, ?string $ip, ?string $userAgent): void
    {
        if (blank($userAgent)) {
            return;
        }
        $key = fn (?string $agent) => implode('|', array_slice(array_values(LoginHistoryRecorder::parseUserAgent((string) $agent)), 0, 3));
        $earlier = UserLoginHistory::where('user_id', $user->id)->where('status', 'Successful')->whereNotNull('user_agent')
            ->latest('id')->limit(200)->pluck('user_agent');
        if ($earlier->isEmpty() || $earlier->contains(fn ($agent) => $key($agent) === $key($userAgent))) {
            return;
        }
        self::send('account_new_device', $user, self::context($ip, $userAgent));
    }
}
