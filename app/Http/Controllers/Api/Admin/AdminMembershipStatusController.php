<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceMembership;
use App\Models\EcommerceMembershipActivity;
use App\Models\User;
use App\Services\AdminFormOptions;
use App\Services\MembershipProrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ban / Set Inactive / Reactivate popups on the Manage Members pages.
 *  - GET  /admin/memberships/status-reasons          the three reason lists (Settings > Variables > Memberships)
 *  - GET  /admin/memberships/{id}/status-record?kind=ban|inactive&source=&email=
 *        what the "Ban Membership – Details" / "Inactive Membership – Details" popups show
 *  - POST /admin/memberships/{id}/reactivate          lifts a ban and/or an inactive status
 * The ban itself is AdminMembershipInsightsController::ban, the inactive one AdminMembershipDeactivationController::deactivate.
 */
class AdminMembershipStatusController extends Controller
{
    private const INACTIVE = ['inactive', 'suspended', 'terminated', 'expired', 'payment_failed'];

    public function reasons(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'ban' => AdminFormOptions::names('membership_ban_reasons'),
            'inactive' => AdminFormOptions::names('membership_inactive_reasons'),
            'reactivate' => AdminFormOptions::names('membership_reactivation_reasons'),
        ]]);
    }

    public function record(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'kind' => 'required|string|in:ban,inactive',
            'source' => 'nullable|string|in:central,local',
            'email' => 'nullable|email',
        ]);
        $source = $validated['source'] ?? 'central';
        [$central, $local, $user] = $this->locate((int) $id, $source, $validated['email'] ?? null);
        if (! $central && ! $local && ! $user) {
            return response()->json(['success' => false, 'message' => 'Membership not found.'], 404);
        }

        if ($validated['kind'] === 'ban') {
            $row = $user ? EcommerceMembershipActivity::where('user_id', $user->id)->where('action', 'banned')->latest('id')->first() : null;
            $details = is_array($row?->details) ? $row->details : [];
            return response()->json(['success' => true, 'data' => self::present([
                'reason' => $details['reason'] ?? null,
                'details' => $details['details'] ?? null,
                'at' => $user?->banned_at?->toIso8601String() ?? $row?->created_at?->toIso8601String(),
                'by' => $details['issued_by'] ?? $row?->actor_name,
                'ip' => $row?->ip_address,
                'user_agent' => $details['user_agent'] ?? null,
            ])]);
        }

        // Inactive: Central keeps it in metadata.deactivation; a local row has its columns + the activity entry.
        $deact = is_array($central['metadata']['deactivation'] ?? null) ? $central['metadata']['deactivation'] : null;
        if (! $deact) {
            $membershipId = $local?->id;
            $row = EcommerceMembershipActivity::query()
                ->where('action', 'deactivated')
                ->when($membershipId, fn ($q) => $q->where('membership_id', $membershipId), fn ($q) => $q->where('user_id', $user?->id ?? 0))
                ->latest('id')->first();
            $deact = array_merge(is_array($row?->details) ? $row->details : [], array_filter([
                'reason' => $local?->deactivation_reason,
                'details' => $local?->deactivation_details,
                'requested_at' => $local?->deactivated_at?->toIso8601String() ?? $row?->created_at?->toIso8601String(),
                'requested_by' => $row?->actor_name,
                'ip_address' => $row?->ip_address,
            ]));
        }

        return response()->json(['success' => true, 'data' => self::present([
            'reason' => $deact['reason'] ?? null,
            'details' => $deact['details'] ?? null,
            'at' => $deact['requested_at'] ?? null,
            'by' => $deact['issued_by'] ?? $deact['requested_by'] ?? null,
            'ip' => $deact['ip_address'] ?? null,
            'user_agent' => $deact['user_agent'] ?? null,
        ])]);
    }

    public function reactivate(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'source' => 'nullable|string|in:central,local',
            'email' => 'nullable|email',
            'reason' => 'required|string|max:255',
            'details' => 'required|string|max:1000',
        ]);
        $source = $validated['source'] ?? 'central';
        [$central, $local, $user] = $this->locate((int) $id, $source, $validated['email'] ?? null);
        if (! $central && ! $local) {
            return response()->json(['success' => false, 'message' => 'Membership not found.'], 404);
        }

        $status = strtolower((string) ($central['status'] ?? $local?->status ?? ''));
        $isInactive = in_array($status, self::INACTIVE, true);
        $isBanned = (bool) $user?->banned_at;
        if (! $isInactive && ! $isBanned) {
            return response()->json(['success' => false, 'message' => 'This membership is already active.'], 422);
        }

        $admin = $request->user();
        $by = self::issuedBy($admin);
        $record = [
            'reason' => $validated['reason'],
            'details' => $validated['details'],
            'previous_status' => $isBanned ? 'banned' : 'inactive',
            'reactivated_at' => now()->toIso8601String(),
            'issued_by' => $by,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ];
        $today = MembershipProrationService::today();

        // 1. Status back to active (a new paid cycle starts today, same as Resume).
        if ($isInactive) {
            if ($central) {
                $metadata = is_array($central['metadata'] ?? null) ? $central['metadata'] : [];
                if (! empty($metadata['deactivation'])) {
                    $metadata['last_deactivation'] = $metadata['deactivation'];
                }
                unset($metadata['deactivation'], $metadata['scheduled_deactivation']);
                $metadata['reactivation'] = $record;
                $response = $this->central('post', '/v1/internal/admin/memberships/update', [
                    'membership_id' => (int) $central['id'],
                    'status' => 'active',
                    'cancel_at_period_end' => false,
                    'final_access_at' => null,
                    'next_billing_date' => $today->toDateString(),
                    'metadata' => $metadata,
                    'admin_authorization_reason' => mb_substr("Reactivated by {$by}. Reason: {$validated['reason']}. Details: {$validated['details']}", 0, 1000),
                ]);
                if (! $response || ! $response->successful()) {
                    return response()->json([
                        'success' => false,
                        'message' => ($response?->json('message') ?: 'Membership service is unavailable.') . ' Membership was not reactivated.',
                    ], $response && $response->status() === 422 ? 422 : 502);
                }
            }
            $localTarget = $local ?: ($user ? EcommerceMembership::where('user_id', $user->id)->latest('updated_at')->first() : null);
            $localTarget?->update([
                'status' => 'Active',
                'deactivated_at' => null,
                'deactivation_scheduled_at' => null,
                'next_billing_date' => $today->toDateString(),
            ]);
        }

        // 2. Lift the ban on this store and in Central.
        if ($isBanned && $user) {
            $user->banned_at = null;
            $user->save();
            $sync = $this->central('post', '/v1/internal/admin/users/ban-status', [
                'email' => $user->email,
                'site_slug' => config('services.mccarvy_site.slug', 'embroidery'),
                'status' => 'active',
            ]);
            if (! $sync || ! $sync->successful()) {
                Log::warning('Membership reactivate: Central unban sync failed for ' . $user->email);
            }
        }

        EcommerceMembershipActivity::create([
            'membership_id' => $source === 'local' ? (int) $id : null,
            'user_id' => $user?->id,
            'source' => $source,
            'action' => $isBanned ? 'unbanned' : 'reactivated',
            'details' => array_merge($record, $source === 'central' ? ['central_membership_id' => (int) $id] : []),
            'performed_by' => 'admin',
            'actor_name' => $admin?->name,
            'ip_address' => $request->ip(),
        ]);

        \App\Services\MembershipNotifier::notify($user?->email ?? $central['user']['email'] ?? null, $isBanned ? 'admin_resumed' : 'reactivate', [
            'plan_name' => $central['plan_name'] ?? $local?->plan_name,
            'previous_status' => $status,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Membership reactivated.',
            'data' => ['status' => $isInactive ? 'active' : $status, 'banned' => false],
        ]);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /** "Super Admin" style label: the admin's name, falling back to their role. */
    public static function issuedBy(?User $admin): string
    {
        return trim((string) ($admin?->name ?: ($admin?->role ?? ''))) ?: 'Admin';
    }

    /** Adds the Device / Browser the popup shows, read from the stored user agent. */
    private static function present(array $r): array
    {
        [$device, $browser] = self::parseUserAgent($r['user_agent'] ?? null);
        unset($r['user_agent']);

        return array_merge($r, ['device' => $device, 'browser' => $browser]);
    }

    /** @return array{0: ?string, 1: ?string} e.g. ["Windows PC", "Chrome 142.0"] */
    public static function parseUserAgent(?string $ua): array
    {
        if (! $ua) {
            return [null, null];
        }
        $device = match (true) {
            (bool) preg_match('/iPad/i', $ua) => 'iPad',
            (bool) preg_match('/iPhone/i', $ua) => 'iPhone',
            (bool) preg_match('/Android/i', $ua) => preg_match('/Mobile/i', $ua) ? 'Android Phone' : 'Android Tablet',
            (bool) preg_match('/Windows/i', $ua) => 'Windows PC',
            (bool) preg_match('/Macintosh|Mac OS X/i', $ua) => 'Mac',
            (bool) preg_match('/CrOS/i', $ua) => 'Chromebook',
            (bool) preg_match('/Linux/i', $ua) => 'Linux PC',
            default => 'Unknown Device',
        };
        $browser = null;
        foreach ([
            'Edge' => '/Edg(?:e|A|iOS)?\/([\d.]+)/',
            'Opera' => '/OPR\/([\d.]+)/',
            'Samsung Internet' => '/SamsungBrowser\/([\d.]+)/',
            'Firefox' => '/(?:Firefox|FxiOS)\/([\d.]+)/',
            'Chrome' => '/(?:Chrome|CriOS)\/([\d.]+)/',
            'Safari' => '/Version\/([\d.]+).*Safari/',
        ] as $name => $re) {
            if (preg_match($re, $ua, $m)) {
                $parts = explode('.', $m[1]);
                $browser = $name . ' ' . $parts[0] . '.' . ($parts[1] ?? '0');
                break;
            }
        }

        return [$device, $browser ?? 'Unknown Browser'];
    }

    /** @return array{0: ?array, 1: ?EcommerceMembership, 2: ?User} */
    private function locate(int $id, string $source, ?string $email): array
    {
        $email = $email ? strtolower($email) : null;
        $central = null;
        $local = null;
        if ($source === 'local') {
            $local = EcommerceMembership::with('user')->find($id);
            if ($local && $email && strtolower((string) $local->user?->email) !== $email) {
                $local = null;
            }
        } else {
            $response = $this->central('get', '/v1/internal/admin/memberships');
            $central = $response && $response->successful()
                ? collect($response->json('data') ?? [])->first(fn ($m) => (int) ($m['id'] ?? 0) === $id)
                : null;
            if ($central && $email && strtolower((string) ($central['user']['email'] ?? '')) !== $email) {
                $central = null;
            }
        }
        $userEmail = $local?->user?->email ?? ($central['user']['email'] ?? null) ?? $email;
        $user = $local?->user ?? ($userEmail ? User::whereRaw('LOWER(email) = ?', [strtolower($userEmail)])->first() : null);

        return [$central, $local, $user];
    }

    private function central(string $method, string $path, array $data = [])
    {
        $url = rtrim((string) config('services.central_auth.url'), '/');
        if ($url === '') {
            return null;
        }
        try {
            $http = Http::acceptJson()->timeout(8)->withHeaders([
                'X-Internal-Notification-Secret' => (string) config('services.internal_notifications.secret'),
            ]);
            return strtolower($method) === 'post' ? $http->post($url . $path, $data) : $http->get($url . $path, $data);
        } catch (\Throwable $e) {
            Log::warning("Membership status central call {$path} failed: " . $e->getMessage());
            return null;
        }
    }
}
