<?php

namespace App\Support;

use App\Models\EcommerceMembership;
use App\Models\EcommercePaymentMethod;
use App\Models\User;
use App\Services\MembershipProrationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fills the values the designed emails show that the action itself did not send along: membership ID,
 * renewal date, card, birthday and so on. A value that is not known stays empty and its line is left out.
 */
final class EmailDesignData
{
    public const ZONE = 'America/New_York';

    /** @var array<string, array> examples for the admin's test email, see examples() */
    private static ?array $examples = null;

    /** Date and time as customers read it: "Dec 22, 2026 • 10:32 AM EST". */
    public static function moment($at = null): string
    {
        return ($at ? Carbon::parse($at) : now())->copy()->setTimezone(self::ZONE)->format('M j, Y • g:i A T');
    }

    public static function firstName(?string $name): string
    {
        return preg_split('/\s+/', trim((string) $name))[0] ?: 'Customer';
    }

    /** Street / city, state ZIP / country, each on its own line. */
    public static function address(array $a): string
    {
        $line = trim((string) (($a['address_line_1'] ?? null) ?: ($a['address'] ?? '')));

        return implode("\n", array_filter([
            $line,
            trim((string) ($a['address_line_2'] ?? '')),
            trim(implode(', ', array_filter([trim((string) ($a['city'] ?? '')), trim(($a['state'] ?? '') . ' ' . (($a['postal_code'] ?? null) ?: ($a['zip_code'] ?? '')))]))),
            trim((string) ($a['country'] ?? '')),
        ]));
    }

    public static function complete(string $event, array $data, ?User $user, ?string $email): array
    {
        return match (true) {
            str_contains($event, 'membership') => self::membership($event, $data, $user, $email),
            str_starts_with($event, 'account_') => self::account($event, $data, $user),
            str_starts_with($event, 'loyalty_') => EmailModuleData::loyalty($event, $data),
            default => $data,
        };
    }

    private static function fill(array $data, array $values): array
    {
        foreach ($values as $key => $value) {
            if (blank($data[$key] ?? null) && filled($value)) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /* ------------------------------------------------------------------ account */

    private static function account(string $event, array $data, ?User $user): array
    {
        $words = [];
        if ($event === 'account_password_changed' && ($data['password_action'] ?? 'changed') !== 'reset') {
            $words = [
                'Your Mecarvi password has been reset' => 'Your Mecarvi password has been changed',
                'Password successfully reset' => 'Password successfully changed',
                'Your Mecarvi account password has been successfully reset.' => 'Your Mecarvi account password has been successfully changed.',
                'Reset on: ' => 'Changed on: ',
                'If you didn’t reset your password' => 'If you didn’t change your password',
            ];
        }
        if ($event === 'account_locked' && blank($data['locked_for'] ?? null)) {
            $data['locked_for'] = 'Contact support';
            $words = [
                'Your Mecarvi account is temporarily locked' => 'Your Mecarvi account is locked',
                'Account temporarily locked' => 'Account locked',
                'we’ve temporarily locked your account' => 'we’ve locked your account',
                'Try again in: ' => 'To unlock it: ',
                'If this was you, wait until the lock expires before trying again.' => 'If this was you, contact support to unlock your account.',
            ];
        }
        if ($event === 'account_dob_updated') {
            $data = self::fill($data, ['birthday' => $user?->dob ? Carbon::parse($user->dob)->format('F j') : null]);
            if (($data['birthday_action'] ?? '') === 'updated') {
                $words = [
                    'Your birthday has been added to your Mecarvi account' => 'Your birthday has been updated on your Mecarvi account',
                    'Date of birth added' => 'Date of birth updated',
                    'successfully added to your Mecarvi account' => 'successfully updated on your Mecarvi account',
                ];
            }
        }

        return self::words($data, $words);
    }

    private static function words(array $data, array $words): array
    {
        return $words ? ['wording' => $words + (array) ($data['wording'] ?? [])] + $data : $data;
    }

    /* ------------------------------------------------------------------ memberships */

    private static function membership(string $event, array $data, ?User $user, ?string $email): array
    {
        $m = self::membershipRow($email, $user, $data['membership_row_id'] ?? null) ?? [];
        $meta = (array) ($m['metadata'] ?? []);
        $day = fn ($v) => CustomerEmailTriggers::day($v);
        $today = now()->setTimezone(self::ZONE)->format('M j, Y');
        $money = fn ($v) => $v === null || $v === '' ? null : CustomerEmailTriggers::money($v, $m['currency'] ?? null);
        $cycle = strtolower((string) (($data['billing_cycle'] ?? null) ?: ($m['billing_cycle'] ?? '')));
        $yearly = str_contains($cycle, 'year') || str_contains($cycle, 'annual');
        $card = self::card($meta, $user, $m['payment_method'] ?? null);
        $next = $day($m['next_billing_date'] ?? null);
        $words = [];

        $data = self::fill($data, [
            'membership_plan' => $m['plan_name'] ?? null,
            'membership_id' => empty($m['id']) ? null : 'MEM-' . Carbon::parse($m['started_at'] ?? $m['created_at'] ?? now())->year . '-' . str_pad((string) $m['id'], 4, '0', STR_PAD_LEFT),
            'billing_cycle' => $cycle === '' ? null : ($yearly ? 'Yearly' : ucfirst($cycle)),
            'payment_method' => $card,
        ]);
        $data['billing_cycle'] = ucfirst((string) ($data['billing_cycle'] ?? ''));
        $price = $money($meta['renewal_price'] ?? $m['price'] ?? null);

        switch ($event) {
            case 'customer_membership_upgraded':
            case 'customer_membership_downgraded':
                // The date sent along is the day of the change, not the next payment.
                $data['next_billing_date'] = $next;
                $data = self::fill($data, [
                    'effective_date' => $today,
                    'amount_paid' => $event === 'customer_membership_upgraded' ? ($data['amount'] ?? null) : '$0.00', // a downgrade is never charged
                    'renewal_amount' => $price,
                ]);
                break;
            case 'customer_membership_subscription':
                $data = self::fill($data, ['activated_date' => $today, 'next_billing_date' => $next, 'amount_paid' => $data['amount'] ?? null]);
                break;
            case 'customer_membership_reactivated':
                $data = self::fill($data, ['reactivated_date' => $today, 'previous_status' => $meta['reactivation']['previous_status'] ?? null]);
                $status = strtolower((string) ($data['previous_status'] ?? ''));
                $data['previous_status'] = ['banned' => 'Suspended', 'canceled' => 'Cancelled'][$status] ?? ucfirst(str_replace('_', ' ', $status));
                break;
            case 'customer_membership_suspended':
                $data = self::fill($data, ['suspended_date' => $today]);
                break;
            case 'customer_membership_renewal_reminder':
                $data = self::fill($data, ['renewal_date' => ($data['next_billing_date'] ?? null) ?: $next, 'renewal_amount' => ($data['amount_due'] ?? null) ?: $price]);
                break;
            case 'customer_membership_payment_failed':
                $failed = (array) ($meta['failed_payment'] ?? []);
                $data = self::fill($data, [
                    'renewal_amount' => ($data['amount_due'] ?? null) ?: $price,
                    'renewal_date' => $day($failed['due_date'] ?? null) ?: $next,
                    'payment_attempt_date' => $day($failed['last_attempt_at'] ?? null) ?: $today,
                    'failure_reason' => $failed['reason'] ?? null,
                ]);
                break;
            case 'customer_membership_expire':
                $end = ($data['expiry_date'] ?? null) ?: $day($m['final_access_at'] ?? null) ?: $next;
                $left = $end ? (int) now()->setTimezone(self::ZONE)->startOfDay()->diffInDays(Carbon::parse($end, self::ZONE)->startOfDay(), false) : null;
                $data = self::fill($data, ['expiry_date' => $end, 'auto_renewal' => 'Disabled', 'days_left' => $left === null || $left < 0 ? null : self::days($left)]);
                break;
            case 'customer_membership_expired':
                $data = self::fill($data, ['expiry_date' => $day($m['final_access_at'] ?? null) ?: $today]);
                break;
            case 'customer_membership_cancelled':
                $now = ($data['cancellation_timing'] ?? '') === 'immediate';
                $data = self::fill($data, [
                    'cancelled_date' => $today,
                    'cancellation_type' => $now ? 'Immediate' : 'End of billing period',
                    'access_end_date' => ($data['access_until'] ?? null) ?: ($now ? $today : ($data['effective_date'] ?? $next)),
                ]);
                if ($now) {
                    $words = ['Your benefits remain available until the end of your current billing period.' => 'Your membership has ended and its benefits are no longer available.'];
                }
                break;
            case 'customer_membership_refund':
                $wallet = ($data['refund_method'] ?? '') === 'wallet';
                $data['refund_method'] = $wallet ? 'Mecarvi Vault wallet' : (($data['refund_method'] ?? null) ?: $card);
                $data = self::fill($data, ['refund_date' => $today, 'refund_reference' => $meta['cancellation']['refund_reference'] ?? $meta['deactivation']['refund_reference'] ?? null]);
                if ($wallet) {
                    $words = [
                        'has been issued to your original payment method.' => 'has been added to your Mecarvi Vault wallet.',
                        'The time it takes to appear in your account depends on your payment provider.' => 'The amount is ready to use in your Mecarvi Vault.',
                    ];
                }
                break;
            case 'membership_plan_changes':
                if (filled($data['new_price'] ?? null)) {
                    // Everyone keeps the price they paid for until their own next renewal.
                    $data['effective_date'] = $next ?: ($data['effective_date'] ?? null);
                    $data = self::fill($data, ['benefits_change' => str_contains((string) ($data['changes'] ?? ''), 'Benefits') ? null : 'Unchanged']);
                } else {
                    $words = [
                        'We’re updating the pricing of your {{membership_plan}} membership. The new rate will apply from your next renewal.' => 'We’re updating your {{membership_plan}} membership. Please read the changes below.',
                        'You can manage your membership before the new rate takes effect.' => 'You can manage your membership at any time.',
                    ];
                }
                break;
        }
        if ($yearly) {
            $words += ['Current monthly rate' => 'Current yearly rate', 'New monthly rate' => 'New yearly rate', 'New monthly renewal' => 'New yearly renewal'];
        } elseif ($cycle !== '' && ! str_contains($cycle, 'month')) {
            $words += ['Current monthly rate' => 'Current rate', 'New monthly rate' => 'New rate', 'New monthly renewal' => 'New renewal amount'];
        }

        return self::words($data, $words);
    }

    public static function days(int $days): string
    {
        return $days === 0 ? 'Ends today' : $days . ($days === 1 ? ' day' : ' days');
    }

    private static function card(array $meta, ?User $user, ?string $method): ?string
    {
        $card = (array) ($meta['payment_card'] ?? []);
        if (filled($card['last4'] ?? null)) {
            return CustomerEmailTriggers::cardName($card['brand'] ?? null, $card['last4']);
        }
        if (str_contains(strtolower((string) $method), 'wallet')) {
            return 'Mecarvi Vault wallet';
        }
        $saved = $user ? EcommercePaymentMethod::where('user_id', $user->id)->orderByDesc('is_default')->latest('id')->first() : null;

        return $saved && $saved->last4 ? CustomerEmailTriggers::cardName($saved->brand, $saved->last4) : null;
    }

    /** The member's membership: from the membership service, completed with the store's own copy. */
    private static function membershipRow(?string $email, ?User $user, $id = null): ?array
    {
        $email = strtolower(trim((string) $email));
        $local = $user ? EcommerceMembership::where('user_id', $user->id)->latest('updated_at')->first()?->toArray() : null;
        $rows = $email === '' || (app()->runningUnitTests() && ! config('services.central_auth.emails_in_tests')) ? [] : self::centralRows($email);
        if ($id) {
            $rows = array_values(array_filter($rows, fn ($r) => (int) $r['id'] === (int) $id)) ?: $rows;
        }
        // A membership that is still running comes before one that ended.
        usort($rows, fn ($a, $b) => [self::ended($a), -$a['id']] <=> [self::ended($b), -$b['id']]);
        $row = $rows[0] ?? null;
        if (! $row) {
            return $local;
        }

        return array_filter($row, fn ($v) => $v !== null && $v !== '') + (($local && strcasecmp((string) $local['plan_name'], (string) $row['plan_name']) === 0) ? $local : []);
    }

    private static function ended(array $row): int
    {
        return in_array(strtolower((string) ($row['status'] ?? '')), ['canceled', 'cancelled', 'expired', 'inactive'], true) ? 1 : 0;
    }

    private static function centralRows(string $email): array
    {
        $decode = fn ($v) => is_array($v) ? $v : (json_decode((string) $v, true) ?: []);
        try {
            return DB::connection('central_auth')->table('central_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->whereRaw('LOWER(u.email) = ?', [$email])->get('m.*')
                ->map(fn ($r) => ['metadata' => $decode($r->metadata ?? null)] + (array) $r)->all();
        } catch (\Throwable) {
            // The membership database is on another server: ask its service.
        }
        $url = rtrim((string) config('services.central_auth.url'), '/');
        if ($url === '') {
            return [];
        }
        try {
            $response = Http::acceptJson()->timeout(10)->connectTimeout(3)
                ->withHeaders(['X-Internal-Notification-Secret' => (string) config('services.internal_notifications.secret')])
                ->get($url . '/v1/internal/admin/memberships');

            return collect($response->successful() ? (array) $response->json('data') : [])
                ->filter(fn ($r) => strtolower((string) ($r['user']['email'] ?? '')) === $email)
                ->map(fn ($r) => ['metadata' => $decode($r['metadata'] ?? null)] + $r)->values()->all();
        } catch (\Throwable $e) {
            Log::warning('Membership details for an email could not be loaded: ' . $e->getMessage());

            return [];
        }
    }

    /* ------------------------------------------------------------------ test emails */

    /** Example values for "Send test email" in the admin; never used for customers. */
    public static function examples(string $event): array
    {
        if (self::$examples === null) {
            self::$examples = require resource_path('email/examples.php');
            $more = require resource_path('email/examples_groups.php');
            self::$examples['groups'] = $more['groups'] + self::$examples['groups'];
            self::$examples['events'] = $more['events'] + self::$examples['events'];
        }

        return (self::$examples['events'][$event] ?? []) + (self::$examples['groups'][explode('_', $event)[0]] ?? []) + self::$examples['all'];
    }
}
