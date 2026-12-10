<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin Sales & CRM "Credit Memo List" (user's mockup, 2026-12-10). Admin panel only.
 * Stored status: pending | issued. Usage ("Apply Credit") is kept in details.usage[].
 * Shown state: pending, active (issued, nothing used), partially_used, fully_redeemed, expired (past expiration with credit left).
 * Stat buckets: pending, issued (not expired), expired.
 */
class AdminCreditMemoListController extends Controller
{
    public const LABELS = ['pending' => 'Pending', 'active' => 'Active', 'partially_used' => 'Partially Used', 'fully_redeemed' => 'Fully Redeemed', 'expired' => 'Expired'];

    public function index(Request $request)
    {
        $today = Carbon::today();
        $all = SalesDocument::query()->where('type', 'credit_memo')->orderByDesc('id')->get();
        $invoiceIds = SalesDocument::query()->where('type', 'invoice')->whereIn('number', $all->map(fn ($m) => $m->details['invoice_number'] ?? null)->filter()->unique())->pluck('id', 'number');
        $rows = $all->map(fn (SalesDocument $m) => $this->row($m, $today, $invoiceIds));

        $stats = [];
        foreach (['total' => $rows, 'pending' => $rows->where('bucket', 'pending'), 'issued' => $rows->where('bucket', 'issued'), 'expired' => $rows->where('bucket', 'expired')] as $k => $group) {
            $stats[$k] = ['count' => $group->count(), 'value' => round((float) $group->sum(fn ($r) => $r['amounts']['original']), 2)];
        }

        $status = (string) $request->query('status', 'all');
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $filtered = $rows
            ->when(in_array($status, ['pending', 'issued', 'expired'], true), fn ($c) => $c->where('bucket', $status))
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                $r['number'], $r['customer']['name'], $r['customer']['contact'] ?? '', $r['customer']['account_number'] ?? '', $r['customer']['email'] ?? '',
                $r['order']['number'] ?? '', $r['invoice']['number'] ?? '', $r['reason'] ?? '',
            ])), $search)))
            ->values();

        $perPage = max(1, min(100, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));

        return response()->json([
            'success' => true,
            'data' => $filtered->forPage($page, $perPage)->values(),
            'meta' => ['total' => $filtered->count(), 'page' => $page, 'per_page' => $perPage],
            'stats' => $stats,
        ]);
    }

    /**
     * Change Status offers every state shown on the cards:
     * pending (not issued yet), active (issued, nothing used), partially_used (records an amount used),
     * fully_redeemed (records the remaining balance as used), expired (ends the credit today).
     */
    public function changeStatus(Request $request, $id)
    {
        $memo = $this->memo($id);
        $data = $request->validate([
            'status' => 'required|in:pending,active,partially_used,fully_redeemed,expired',
            'amount' => 'required_if:status,partially_used|nullable|numeric|min:0.01',
            'date' => 'required_if:status,partially_used,fully_redeemed|nullable|date|before_or_equal:today',
            'reference' => 'nullable|string|max:120',
            'expiration_date' => 'nullable|date|after_or_equal:today',
            'note' => 'nullable|string|max:2000',
        ], [
            'amount.required_if' => 'Enter the amount used.',
            'date.required_if' => 'Enter the date the credit was used.',
            'date.before_or_equal' => 'The date cannot be in the future.',
            'expiration_date.after_or_equal' => 'The new expiration date cannot be in the past.',
        ]);
        $today = Carbon::today();
        $current = $this->row($memo, $today, collect())['state'];
        $to = $data['status'];
        if ($to === $current) {
            return $this->fail('This credit memo is already ' . self::LABELS[$to] . '.');
        }
        $used = $this->used($memo);
        $remaining = round((float) $memo->total - $used, 2);
        $details = $memo->details ?? [];
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $newExp = $data['expiration_date'] ?? null;
        $actorNote = $note;

        switch ($to) {
            case 'pending':
                if ($used > 0) {
                    return $this->fail('Credit has already been used from this memo, so it cannot go back to Pending.');
                }
                unset($details['expired_on']);
                $status = 'pending';
                break;

            case 'active':
                if ($used > 0) {
                    return $this->fail('Credit has already been used from this memo. It stays ' . ($remaining > 0 ? 'Partially Used' : 'Fully Redeemed') . '.');
                }
                if ($this->isExpired($memo, $today)) {
                    if (! $newExp) {
                        return $this->fail('This credit memo has expired. Enter a new expiration date to make it active again.', ['expiration_date' => ['Enter a new expiration date.']]);
                    }
                    $details['expiration_date'] = $newExp;
                }
                unset($details['expired_on']);
                $status = 'issued';
                break;

            case 'partially_used':
            case 'fully_redeemed':
                if ($remaining <= 0) {
                    return $this->fail('No credit is left on this memo.');
                }
                if ($this->isExpired($memo, $today) && ! $newExp) {
                    return $this->fail('This credit memo has expired. Enter a new expiration date to use it.', ['expiration_date' => ['Enter a new expiration date.']]);
                }
                if ($newExp) {
                    $details['expiration_date'] = $newExp;
                    unset($details['expired_on']);
                }
                $amount = $to === 'fully_redeemed' ? $remaining : round((float) $data['amount'], 2);
                if ($to === 'partially_used' && $amount >= $remaining) {
                    return $this->fail('That uses the whole remaining balance ($' . number_format($remaining, 2) . '). Choose Fully Redeemed instead.', ['amount' => ['Must be less than $' . number_format($remaining, 2) . '.']]);
                }
                $details['usage'] = array_values(array_merge($details['usage'] ?? [], [[
                    'amount' => $amount,
                    'date' => $data['date'],
                    'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                    'note' => $note,
                    'by' => $request->user()?->name,
                    'at' => now()->toIso8601String(),
                ]]));
                $actorNote = trim('$' . number_format($amount, 2) . ' used' . (($data['reference'] ?? '') ? ' on ' . $data['reference'] : '') . '. Remaining $' . number_format($remaining - $amount, 2) . '. ' . ($note ?? ''));
                $status = 'issued';
                break;

            default: // expired
                if ($remaining <= 0) {
                    return $this->fail('A fully redeemed credit memo cannot expire.');
                }
                $details['expired_on'] = $today->toDateString();
                $status = 'issued';
        }

        $details = SalesDocument::withActivity($details, 'status_' . $to, 'Status changed to ' . self::LABELS[$to], $actorNote, $request->user());
        $memo->update(['status' => $status, 'details' => $details]);

        return response()->json(['success' => true, 'message' => "Credit memo {$memo->number} is now " . self::LABELS[$to] . '.']);
    }

    /** Record credit used (e.g. taken off an invoice or order). */
    public function apply(Request $request, $id)
    {
        $memo = $this->memo($id);
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date|before_or_equal:today',
            'reference' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:2000',
        ], ['date.before_or_equal' => 'The date cannot be in the future.']);
        if ($memo->status !== 'issued') {
            return response()->json(['success' => false, 'message' => 'Issue the credit memo before applying credit from it.'], 422);
        }
        if (! empty($memo->details['expired_on'])) {
            return response()->json(['success' => false, 'message' => 'This credit memo was marked expired. Set it Active with a new expiration date first.'], 422);
        }
        $exp = $memo->details['expiration_date'] ?? null;
        if ($exp && Carbon::parse($data['date'])->gt(Carbon::parse($exp))) {
            return response()->json(['success' => false, 'message' => 'This credit memo expired on ' . Carbon::parse($exp)->format('M j, Y') . '.', 'errors' => ['date' => ['The credit expired before this date.']]], 422);
        }
        $remaining = round((float) $memo->total - $this->used($memo), 2);
        $amount = round((float) $data['amount'], 2);
        if ($amount > $remaining) {
            return response()->json(['success' => false, 'message' => 'Only $' . number_format($remaining, 2) . ' is left on this credit memo.', 'errors' => ['amount' => ['Cannot be more than the remaining balance ($' . number_format($remaining, 2) . ').']]], 422);
        }

        $details = $memo->details ?? [];
        $details['usage'] = array_values(array_merge($details['usage'] ?? [], [[
            'amount' => $amount,
            'date' => $data['date'],
            'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'by' => $request->user()?->name,
            'at' => now()->toIso8601String(),
        ]]));
        $left = round($remaining - $amount, 2);
        $details = SalesDocument::withActivity($details, 'credit_applied', 'Credit applied: $' . number_format($amount, 2),
            trim(($data['reference'] ?? '') ? 'Reference ' . $data['reference'] . '. ' : '') . 'Remaining $' . number_format($left, 2) . '.', $request->user());
        $memo->update(['details' => $details]);

        return response()->json(['success' => true, 'message' => '$' . number_format($amount, 2) . " applied from {$memo->number}. Remaining balance $" . number_format($left, 2) . '.']);
    }

    public function activity($id)
    {
        $memo = $this->memo($id);
        $events = collect($memo->details['activity'] ?? []);
        if (! $events->contains('action', 'created')) {
            $events->prepend(['action' => 'created', 'label' => 'Credit memo created', 'note' => null, 'by' => optional(\App\Models\User::find($memo->created_by))->name, 'at' => optional($memo->created_at)->toIso8601String()]);
        }

        return response()->json(['success' => true, 'data' => ['number' => $memo->number, 'events' => $events->sortByDesc('at')->values()]]);
    }

    public function destroy($id)
    {
        $memo = $this->memo($id);
        if ($this->used($memo) > 0) {
            return response()->json(['success' => false, 'message' => 'Credit has been applied from this memo, so it cannot be deleted.'], 422);
        }
        $number = $memo->number;
        $memo->delete();

        return response()->json(['success' => true, 'message' => "Credit memo {$number} deleted."]);
    }

    /* ---------------------------------------------------------------- helpers */

    private function row(SalesDocument $m, Carbon $today, Collection $invoiceIds): array
    {
        $c = $m->customer ?? [];
        $d = $m->details ?? [];
        $original = round((float) $m->total, 2);
        $used = min($original, $this->used($m));
        $remaining = round($original - $used, 2);
        $expired = $this->isExpired($m, $today);

        if ($m->status === 'pending') {
            [$state, $bucket] = ['pending', 'pending'];
        } elseif ($remaining <= 0) {
            [$state, $bucket] = ['fully_redeemed', 'issued'];
        } elseif ($expired) {
            [$state, $bucket] = ['expired', 'expired'];
        } else {
            [$state, $bucket] = [$used > 0 ? 'partially_used' : 'active', 'issued'];
        }

        $invNumber = $d['invoice_number'] ?? null;
        $invoiceHref = null;
        if ($invNumber && isset($invoiceIds[$invNumber])) {
            $invoiceHref = '/admin/invoices/' . $invoiceIds[$invNumber];
        } elseif ($invNumber && $m->order_id && $invNumber === 'INV-' . ($d['order_number'] ?? '')) {
            $invoiceHref = '/admin/orders/' . $m->order_id;
        }
        $business = (string) ($c['business_name'] ?? '');

        return [
            'id' => $m->id,
            'number' => $m->number,
            'status' => $m->status,
            'state' => $state,
            'bucket' => $bucket,
            'customer' => [
                'name' => $business ?: ($c['customer_name'] ?? 'Customer'),
                'is_business' => $business !== '',
                'contact' => $business !== '' ? ($c['customer_name'] ?? null) : null,
                'account_number' => ($c['account_number'] ?? '') ?: null,
                'address' => $this->splitAddress((string) ($c['address'] ?? '')),
                'email' => $c['email'] ?? null,
            ],
            'credit_date' => $d['credit_date'] ?? optional($m->created_at)->toDateString(),
            'expiration_date' => $d['expired_on'] ?? ($d['expiration_date'] ?? null),
            'order' => $m->order_id ? ['id' => $m->order_id, 'number' => $d['order_number'] ?? null] : null,
            'invoice' => $invNumber ? ['number' => $invNumber, 'href' => $invoiceHref] : null,
            'reason' => $d['reason'] ?? null,
            'amounts' => ['original' => $original, 'remaining' => $remaining, 'used' => round($used, 2)],
            'can' => [
                'apply' => $m->status === 'issued' && $remaining > 0 && ! $expired,
                'change_status' => $remaining > 0 || $m->status === 'pending',
                'delete' => $used <= 0,
            ],
        ];
    }

    /** Past its expiration date, or marked expired from Change Status. */
    private function isExpired(SalesDocument $m, Carbon $today): bool
    {
        $d = $m->details ?? [];

        return ! empty($d['expired_on']) || (! empty($d['expiration_date']) && Carbon::parse($d['expiration_date'])->lt($today));
    }

    private function fail(string $message, array $errors = [])
    {
        return response()->json(['success' => false, 'message' => $message] + ($errors ? ['errors' => $errors] : []), 422);
    }

    private function used(SalesDocument $m): float
    {
        return round((float) collect($m->details['usage'] ?? [])->sum('amount'), 2);
    }

    private function splitAddress(string $address): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\n]/', $address))));
        if (count($parts) <= 2) {
            return $parts;
        }

        return [implode(', ', array_slice($parts, 0, -2)), implode(', ', array_slice($parts, -2))];
    }

    private function memo($id): SalesDocument
    {
        return SalesDocument::query()->where('type', 'credit_memo')->find((int) $id)
            ?? throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['success' => false, 'gone' => true, 'message' => 'This credit memo no longer exists. It may have been deleted in another tab. The list has been refreshed.'], 404));
    }
}
