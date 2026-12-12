<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the canonical customer/business account number from Central Auth (the user panel),
 * falling back to the local user record only when it is not a legacy CUS-/CUST- placeholder.
 */
class CentralAccountNumber
{
    private static bool $centralDown = false;

    /** @var array<string, ?string> */
    private static array $cache = [];

    /**
     * Batch-lookup Central Auth account numbers keyed by lowercase email.
     *
     * @param  iterable<int, string|null>  $emails
     * @return array<string, string>
     */
    public static function mapByEmails(iterable $emails): array
    {
        if (self::$centralDown) {
            return [];
        }

        $normalized = [];
        foreach ($emails as $email) {
            $e = strtolower(trim((string) $email));
            if ($e !== '' && ! array_key_exists($e, self::$cache)) {
                $normalized[$e] = true;
            }
        }

        $missing = array_keys($normalized);
        if (! empty($missing)) {
            try {
                $rows = DB::connection('central_auth')
                    ->table('users')
                    ->whereIn(DB::raw('LOWER(email)'), $missing)
                    ->get(['email', 'account_number']);

                foreach ($missing as $m) {
                    self::$cache[$m] = null;
                }
                foreach ($rows as $row) {
                    $key = strtolower(trim((string) ($row->email ?? '')));
                    $num = trim((string) ($row->account_number ?? ''));
                    if ($key !== '' && $num !== '') {
                        self::$cache[$key] = $num;
                    }
                }
            } catch (\Throwable) {
                self::$centralDown = true;
            }
        }

        $out = [];
        foreach ($emails as $email) {
            $e = strtolower(trim((string) $email));
            if ($e !== '' && ! empty(self::$cache[$e])) {
                $out[$e] = self::$cache[$e];
            }
        }

        return $out;
    }

    public static function forEmail(?string $email): ?string
    {
        $e = strtolower(trim((string) $email));
        if ($e === '') {
            return null;
        }
        $map = self::mapByEmails([$e]);

        return $map[$e] ?? null;
    }

    public static function isLegacyPlaceholder(?string $value): bool
    {
        $v = strtoupper(trim((string) $value));

        return $v === '' || str_starts_with($v, 'CUST-') || str_starts_with($v, 'CUS-');
    }

    public static function resolve(?string $centralAccountNumber, ?User $localUser, bool $isBusiness = false): ?string
    {
        $central = trim((string) $centralAccountNumber);
        if ($central !== '' && ! self::isLegacyPlaceholder($central)) {
            return $central;
        }

        if ($localUser && $localUser->email) {
            $lookedUp = self::forEmail($localUser->email);
            if ($lookedUp && ! self::isLegacyPlaceholder($lookedUp)) {
                return $lookedUp;
            }
        }

        if ($localUser && $localUser->customer_account_number && ! self::isLegacyPlaceholder($localUser->customer_account_number)) {
            $localNum = trim((string) $localUser->customer_account_number);
            if ($isBusiness && str_starts_with($localNum, 'ME') && ! str_starts_with($localNum, 'MEB')) {
                return 'MEB' . substr($localNum, 2);
            }

            return $localNum;
        }

        if ($localUser) {
            $year = $localUser->created_at ? $localUser->created_at->format('y') : now()->format('y');
            $prefix = $isBusiness ? 'MEB-' : 'ME-';

            return $prefix . $year . str_pad((string) $localUser->id, 6, '0', STR_PAD_LEFT);
        }

        return null;
    }
}
