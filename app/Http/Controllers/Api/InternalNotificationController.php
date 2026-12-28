<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;

class InternalNotificationController extends Controller
{
    public function __construct(private readonly EmailNotificationService $emails) {}

    /**
     * Called by Central / Business Auth APIs after every login attempt so it shows in the
     * admin customer profile "Login History" tab.
     */
    public function loginEvent(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'success' => ['required', 'boolean'],
            'ip' => ['nullable', 'string', 'max:64'],
            'user_agent' => ['nullable', 'string', 'max:2000'],
            'failure_reason' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:50'],
        ]);

        $user = \App\Models\User::whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])->first();
        if (! $user) {
            return response()->json(['success' => true, 'recorded' => false]);
        }

        if ($validated['success']) {
            \App\Services\AccountEmails::signedIn($user, $validated['ip'] ?? null, $validated['user_agent'] ?? null);
        }
        \App\Services\LoginHistoryRecorder::record(
            $user,
            $validated['ip'] ?? null,
            $validated['user_agent'] ?? null,
            (bool) $validated['success'],
            $validated['failure_reason'] ?? null,
            $validated['source'] ?? 'central'
        );

        return response()->json(['success' => true, 'recorded' => true]);
    }

    /**
     * Account and security emails of Central / Business Auth (codes, password reset, lockout, profile
     * changes), so they use the templates edited in the admin. "sent" is false when the email did not
     * go out; the caller then sends its own copy.
     */
    public function accountEmail(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Internal-Notification-Secret'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }
        $validated = $request->validate([
            'event' => ['required', \Illuminate\Validation\Rule::in(array_merge(\App\Services\AccountEmails::FROM_SIGN_IN, ['account_phone_otp']))],
            'email' => ['required_unless:event,account_phone_otp', 'nullable', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'audience' => ['nullable', 'in:customer,business'],
            'ip' => ['nullable', 'string', 'max:64'],
            'user_agent' => ['nullable', 'string', 'max:2000'],
            'data' => ['nullable', 'array', 'max:20'],
            'data.*' => ['nullable', 'string', 'max:2000'],
        ]);
        $data = array_filter(['customer_name' => $validated['name'] ?? null] + ($validated['data'] ?? []), fn ($v) => filled($v))
            + \App\Services\AccountEmails::context($validated['ip'] ?? null, $validated['user_agent'] ?? null);
        $audience = $validated['audience'] ?? 'customer';

        // The phone code goes out by text message, from the caller: only its wording comes from here.
        if ($validated['event'] === 'account_phone_otp') {
            return response()->json(['success' => true, 'sent' => false, 'text' => $this->emails->smsText('account_phone_otp', $data, $audience)]);
        }

        $code = $data['verification_code'] ?? $data['reset_url'] ?? null;
        $logs = $this->emails->sendEvent($validated['event'], $data, $validated['email'], ['email'], true, array_filter([
            'audience' => $audience,
            // The same change can reach us from two services; a code or link is always a new email.
            'dedupe' => $code ? hash('sha256', $code) : \App\Services\AccountEmails::change($data),
        ]));

        return response()->json(['success' => true, 'sent' => collect($logs)->contains(fn ($log) => $log?->recipient_type === 'customer' && $log->status === 'sent')]);
    }

    public function riskSync(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'emails' => ['required', 'array', 'min:1'],
            'emails.*' => ['required', 'email', 'max:255'],
            'risk_level' => ['required', 'string', 'in:low,medium,high'],
            'risk_reason' => ['nullable', 'string', 'max:1000'],
            'benefit_eligible' => ['required', 'boolean'],
        ]);

        $emails = array_values(array_unique(array_map(
            fn (string $email) => strtolower(trim($email)),
            $validated['emails']
        )));

        $updated = \App\Models\User::whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), $emails)
            ->update([
                'risk_level' => $validated['risk_level'],
                'risk_reason' => $validated['risk_reason'] ?? null,
                'benefit_eligible' => (bool) $validated['benefit_eligible'],
            ]);

        return response()->json([
            'success' => true,
            'updated' => $updated,
        ]);
    }

    public function userRegistered(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'site_name' => ['nullable', 'string', 'max:255'],
            'audience' => ['nullable', 'in:customer,business'],
        ]);
        $audience = $validated['audience'] ?? null;

        $logs = $this->emails->sendEvent('user_registered', [
            'account_type' => $audience ? ($audience === 'business' ? 'Business' : 'Personal') : null,
            'customer_name' => $validated['name'],
            'customer_email' => $validated['email'],
            'site_name' => $validated['site_name'] ?? config('app.name', 'Mecarvi Embroidery'),
        ], $validated['email'], null, true, array_filter(['audience' => $audience]));

        // The second email of a new account: welcome to its Vault.
        try {
            if ($user = $this->localUser($validated['name'], $validated['email'], $audience === 'business' ? 'business' : 'customer')) {
                \App\Services\VaultEmails::opened($user);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Vault welcome email failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'data' => ['logs' => $logs],
        ]);
    }

    /** The account in this database; made here when the customer has not signed in yet (the first sign-in updates it). */
    private function localUser(string $name, string $email, string $role): ?\App\Models\User
    {
        $find = fn () => \App\Models\User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
        if ($user = $find()) {
            return $user;
        }
        try {
            $user = \App\Models\User::create([
                'name' => $name,
                'email' => strtolower(trim($email)),
                'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(32)),
                'role' => $role,
            ]);
            \Spatie\Permission\Models\Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $user->assignRole($role);

            return $user;
        } catch (\Throwable) {
            return $find(); // made at the same moment by another request
        }
    }

    /**
     * Called by the Central Auth API when a new user registers via an affiliate referral link.
     * Looks up the affiliate by code, creates the referral record, and credits wallets.
     */
    public function referralRegistered(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'email'         => ['required', 'email', 'max:255'],
            'referral_code' => ['required', 'string', 'max:100'],
            'site_name'     => ['nullable', 'string', 'max:255'],
        ]);

        $referralCode = strtoupper(trim($validated['referral_code']));
        $newUserEmail = strtolower(trim($validated['email']));

        // Look up the affiliate by code (case-insensitive, must be Active)
        $affiliate = \App\Models\EcommerceAffiliate::whereRaw('UPPER(affiliate_code) = ?', [$referralCode])
            ->where('status', 'Active')
            ->first();

        if (! $affiliate || ! $affiliate->user) {
            return response()->json([
                'success' => false,
                'message' => 'Affiliate code not found or inactive.',
            ], 404);
        }

        $referrer = $affiliate->user;

        $affiliateSettings = \App\Services\AffiliateCommissionService::settings();
        if (! \App\Services\AffiliateCommissionService::flag($affiliateSettings, 'program_active')) {
            return response()->json(['success' => false, 'message' => 'Affiliate program is not active.'], 403);
        }

        // Self-referral guard, including +alias and Gmail dot tricks.
        $normalizeEmail = function (string $e): string {
            [$local, $domain] = array_pad(explode('@', strtolower(trim($e)), 2), 2, '');
            $local = explode('+', $local)[0];
            if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
                $local = str_replace('.', '', $local);
            }
            return $local . '@' . $domain;
        };
        if ($normalizeEmail((string) $referrer->email) === $normalizeEmail($newUserEmail)) {
            return response()->json(['success' => false, 'message' => 'Self referrals are not allowed.'], 422);
        }

        // Find the newly registered user in our local DB.
        // NOTE: The new user registered in Central Auth — they may not yet exist in the Core API DB
        // (they only get synced here on first login). To guarantee the referee wallet credit fires
        // immediately, we create a local mirror user on-the-fly if one doesn't exist yet.
        $newUser = \App\Models\User::whereRaw('LOWER(email) = ?', [$newUserEmail])->first();

        if (! $newUser) {
            // Mirror the user locally so we can credit their wallet right now.
            // On their first login the sync process will update this row (same email = same record).
            try {
                $newUser = \App\Models\User::create([
                    'name'     => $validated['name'],
                    'email'    => $validated['email'],
                    'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(32)),
                    'role'     => 'customer',
                ]);

                // Assign the Spatie 'customer' role (if it exists)
                try { $newUser->assignRole('customer'); } catch (\Exception $e) {}
            } catch (\Exception $e) {
                // If creation fails (e.g. race condition / duplicate), try fetching again
                $newUser = \App\Models\User::whereRaw('LOWER(email) = ?', [$newUserEmail])->first();
            }
        }

        if ($newUser && (int) $newUser->id === (int) $referrer->id) {
            return response()->json(['success' => false, 'message' => 'Self referrals are not allowed.'], 422);
        }

        // Signup rewards (both sides) come from the dynamic affiliate settings.
        $rewardReferrer = \App\Services\AffiliateCommissionService::flag($affiliateSettings, 'earn_sign_referrer')
            ? (float) $affiliateSettings['referral_reward_referrer'] : 0.00;
        $rewardReferee = \App\Services\AffiliateCommissionService::flag($affiliateSettings, 'earn_sign_referee')
            ? (float) $affiliateSettings['referral_reward_referee'] : 0.00;

        // Fraud & security: a flagged signup is still recorded, but earns no signup reward.
        $ip = $request->input('ip_address') ?: $request->ip();
        $fraud = null;
        if (($newUser && $newUser->benefit_eligible === false) || ($referrer && $referrer->benefit_eligible === false)) {
            $fraud = 'Account restricted from promotional benefits';
        } elseif (\App\Services\AffiliateCommissionService::flag($affiliateSettings, 'require_unique_ip') && $ip
            && \App\Models\EcommerceReferral::where('referrer_id', $referrer->id)->where('ip_address', $ip)->exists()) {
            $fraud = 'Multiple referrals from the same IP address';
        } elseif (\App\Services\AffiliateCommissionService::flag($affiliateSettings, 'monitor_suspicious')
            && \App\Models\EcommerceReferral::where('referrer_id', $referrer->id)->where('created_at', '>=', now()->subDay())->count() >= 20) {
            $fraud = 'Suspicious activity: too many referrals in 24 hours';
        }
        if ($fraud) {
            \Illuminate\Support\Facades\Log::warning("Affiliate signup fraud check: {$fraud} (referrer {$referrer->id}, email {$newUserEmail})");
            $rewardReferrer = 0.00;
            $rewardReferee = 0.00;
        }

        // A user can only ever be referred once globally, by the first valid referrer.
        $alreadyReferred = \App\Models\EcommerceReferral::where(function ($q) use ($newUser, $newUserEmail) {
            $q->where('referred_email', $newUserEmail);
            if ($newUser) {
                $q->orWhere('referred_id', $newUser->id);
            }
        })->exists();

        if ($alreadyReferred) {
            return response()->json([
                'success' => true,
                'message' => 'User was already referred.',
            ]);
        }

        // Create the referral under a lock.
        $referral = \Illuminate\Support\Facades\DB::transaction(function () use ($referrer, $newUser, $newUserEmail, $ip) {
            $existing = \App\Models\EcommerceReferral::where(function ($q) use ($newUser, $newUserEmail) {
                $q->where('referred_email', $newUserEmail);
                if ($newUser) {
                    $q->orWhere('referred_id', $newUser->id);
                }
            })
            ->lockForUpdate()
            ->exists();

            if ($existing) {
                return null;
            }

            return \App\Models\EcommerceReferral::create([
                'referrer_id'            => $referrer->id,
                'referred_id'            => $newUser?->id,
                'referred_email'         => $newUserEmail,
                'reward_amount_referrer' => 0,
                'reward_amount_referee'  => 0,
                'ip_address'             => $ip,
            ]);
        });

        if (! $referral) {
            return response()->json([
                'success' => true,
                'message' => 'Referral already processed.',
            ]);
        }

        $affiliate->increment('total_referrals');

        // Referrer signup reward is an affiliate earning: it goes to the affiliate earnings balance
        // (convert to wallet or withdraw to bank), never straight into the wallet.
        $creditedReferrer = 0.00;
        if ($rewardReferrer > 0) {
            $creditedReferrer = $rewardReferrer;
            $affiliate->increment('total_earnings', $rewardReferrer);
        }

        // Credit new-user wallet now if they exist locally; otherwise it is credited on first login
        // (CentralAuthTokenMiddleware) using the planned amount stored on the referral.
        $storedReferee = $rewardReferee;
        if ($rewardReferee > 0 && $newUser) {
            $ok = \App\Services\WalletService::adjustWallet(
                $newUser->id,
                $rewardReferee,
                'Affiliate Earned',
                'Welcome reward for joining via referral code ' . $referralCode,
                'referral-signup-' . $referral->id . '-referee'
            );
            if (! $ok) {
                \Illuminate\Support\Facades\Log::error("Referral {$referral->id}: referee welcome credit failed.");
                $storedReferee = 0.00;
            }
        }

        $referral->update([
            'reward_amount_referrer' => $creditedReferrer,
            'reward_amount_referee'  => $storedReferee,
        ]);

        if ($creditedReferrer > 0) {
            \App\Services\AffiliateCommissionService::syncSignupCommissions((int) $referrer->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Referral processed and rewards credited.',
        ]);
    }

    public function checkEmail(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $email = strtolower(trim($validated['email']));

        $exists = \App\Models\User::whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('password')
            ->exists();

        return response()->json([
            'success' => true,
            'exists' => $exists,
        ]);
    }

    public function fetchUserCredentials(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $email = strtolower(trim($validated['email']));

        $user = \App\Models\User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'password' => $user->password,
                    'email_verified_at' => $user->email_verified_at ? $user->email_verified_at->toIso8601String() : null,
                ],
            ],
        ]);
    }

    public function verifyUserId(Request $request)
    {
        $secret = (string) config('services.internal_notifications.secret');
        $provided = (string) $request->header('X-Internal-Notification-Secret');

        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = \App\Models\User::find($validated['user_id']);

        $valid = $user && strtolower(trim($user->email)) === $email;

        return response()->json([
            'success' => true,
            'valid' => $valid,
        ]);
    }
}
