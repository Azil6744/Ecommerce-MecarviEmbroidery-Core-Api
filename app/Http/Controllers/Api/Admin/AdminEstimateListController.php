<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admin Sales & CRM "Estimate List" (user's mockup, 2026-12-10). Admin panel only.
 * Estimates come from the Estimate Builder (sales_documents, type estimate).
 * Status: pending | approved | declined; the date it changed is kept in details.status_changed.
 */
class AdminEstimateListController extends Controller
{
    public const STATUSES = ['pending', 'approved', 'declined'];

    public function index(Request $request)
    {
        $today = Carbon::today();
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'all';
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $perPage = max(1, min(100, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));

        $all = SalesDocument::query()->where('type', 'estimate')->orderByDesc('id')->get()->map(fn (SalesDocument $d) => $this->row($d, $today));

        $stats = ['total' => $all->count()];
        $overview = ['total_value' => round((float) $all->sum('amount'), 2)];
        foreach (self::STATUSES as $s) {
            $group = $all->where('status', $s);
            $stats[$s] = $group->count();
            $overview[$s . '_value'] = round((float) $group->sum('amount'), 2);
        }

        $rows = $all
            ->when($status !== 'all', fn ($c) => $c->where('status', $status))
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                $r['number'], $r['customer']['name'], $r['customer']['contact'], $r['customer']['account_number'], $r['customer']['email'],
            ])), $search)))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $rows->forPage($page, $perPage)->values(),
            'meta' => ['total' => $rows->count(), 'page' => $page, 'per_page' => $perPage],
            'stats' => $stats,
            'overview' => $overview,
        ]);
    }

    public function changeStatus(Request $request, $id)
    {
        $doc = $this->estimate($id);
        $data = $request->validate([
            'status' => 'required|in:' . implode(',', self::STATUSES),
            'note' => 'nullable|string|max:2000',
        ]);
        if ($data['status'] === $doc->status) {
            return response()->json(['success' => false, 'message' => "This estimate is already {$doc->status}."], 422);
        }
        if (! empty($doc->details['converted_invoice'])) {
            return response()->json(['success' => false, 'message' => 'This estimate was converted to invoice ' . $doc->details['converted_invoice']['number'] . ' and its status can no longer change.'], 422);
        }

        $details = $doc->details ?? [];
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $details['status_changed'] = $data['status'] === 'pending' ? null : ['status' => $data['status'], 'date' => Carbon::today()->toDateString(), 'note' => $note, 'by' => $request->user()?->name];
        $details = SalesDocument::withActivity($details, 'status_' . $data['status'], 'Status changed to ' . ucfirst($data['status']), $note, $request->user());
        $doc->update(['status' => $data['status'], 'details' => $details]);

        return response()->json(['success' => true, 'message' => "Estimate {$doc->number} marked as {$data['status']}."]);
    }

    public function duplicate(Request $request, $id)
    {
        $src = $this->estimate($id);
        $details = array_diff_key($src->details ?? [], array_flip(['status_changed', 'activity', 'converted_invoice']));
        $today = Carbon::today();
        $details['estimate_date'] = $today->toDateString();
        $details['payment_due_date'] = $today->copy()->addDays($this->termDays($details['payment_terms'] ?? '') ?: 30)->toDateString();
        $details = SalesDocument::withActivity($details, 'created', 'Estimate created', "Duplicated from {$src->number}.", $request->user());

        $doc = DB::transaction(fn () => SalesDocument::create([
            'type' => 'estimate',
            'number' => app(SalesDocumentController::class)->nextNumber('estimate', true),
            'status' => 'pending',
            'user_id' => $src->user_id,
            'customer' => $src->customer,
            'details' => $details,
            'items' => $src->items,
            'charges' => $src->charges,
            'totals' => $src->totals,
            'attachments' => $src->attachments,
            'message' => $src->message,
            'terms' => $src->terms,
            'total' => $src->total,
            'currency' => $src->currency,
            'created_by' => $request->user()?->id,
        ]));

        return response()->json(['success' => true, 'message' => "Estimate {$doc->number} created from {$src->number}.", 'data' => ['id' => $doc->id]], 201);
    }

    /**
     * Approved estimate -> new unpaid invoice with the same customer, items and charges.
     * The invoice opens in edit mode so the admin can check it; fulfillment and completion date come from the estimate.
     */
    public function convert(Request $request, $id)
    {
        $src = $this->estimate($id);
        if ($done = $src->details['converted_invoice'] ?? null) {
            return response()->json(['success' => false, 'message' => "This estimate was already converted to invoice {$done['number']}.", 'data' => $done], 422);
        }
        if ($src->status !== 'approved') {
            return response()->json(['success' => false, 'message' => 'Only an approved estimate can be converted to an invoice. Approve it first.'], 422);
        }

        $today = Carbon::today();
        $terms = $src->details['payment_terms'] ?? 'Net 30';
        $details = [
            'invoice_date' => $today->toDateString(),
            'valid_until' => $today->copy()->addDays($this->termDays($terms))->toDateString(),
            'payment_terms' => $terms,
            'source_estimate_number' => $src->number,
        ] + array_filter(array_intersect_key($src->details ?? [], array_flip(['fulfillment_method', 'estimated_completion_date'])));
        $details = SalesDocument::withActivity($details, 'created', 'Invoice created', "Converted from estimate {$src->number}.", $request->user());

        $invoice = DB::transaction(function () use ($src, $details, $request) {
            $invoice = SalesDocument::create([
                'type' => 'invoice',
                'number' => app(SalesDocumentController::class)->nextNumber('invoice', true),
                'status' => 'unpaid',
                'user_id' => $src->user_id,
                'related_document_id' => $src->id,
                'customer' => $src->customer,
                'details' => $details,
                'items' => $src->items,
                'charges' => $src->charges,
                'totals' => $src->totals,
                'attachments' => $src->attachments,
                'message' => 'Thank you for your business! Please find your invoice below.',
                'terms' => $src->terms,
                'total' => $src->total,
                'currency' => $src->currency,
                'created_by' => $request->user()?->id,
            ]);
            $srcDetails = $src->details ?? [];
            $srcDetails['converted_invoice'] = ['id' => $invoice->id, 'number' => $invoice->number];
            $srcDetails = SalesDocument::withActivity($srcDetails, 'converted', 'Converted to invoice', "Invoice {$invoice->number} created.", $request->user());
            $src->update(['details' => $srcDetails]);

            return $invoice;
        });

        return response()->json(['success' => true, 'message' => "Invoice {$invoice->number} created from {$src->number}. Check the fulfillment details and save.", 'data' => ['id' => $invoice->id, 'number' => $invoice->number]], 201);
    }

    public function destroy($id)
    {
        $doc = $this->estimate($id);
        if (! empty($doc->details['converted_invoice'])) {
            return response()->json(['success' => false, 'message' => 'This estimate was converted to invoice ' . $doc->details['converted_invoice']['number'] . ' and cannot be deleted.'], 422);
        }
        $number = $doc->number;
        $doc->delete();

        return response()->json(['success' => true, 'message' => "Estimate {$number} deleted."]);
    }

    public function activity($id)
    {
        $doc = $this->estimate($id);
        $events = collect($doc->details['activity'] ?? []);
        if (! $events->contains('action', 'created')) {
            $events->prepend(['action' => 'created', 'label' => 'Estimate created', 'note' => null, 'by' => optional(\App\Models\User::find($doc->created_by))->name, 'at' => optional($doc->created_at)->toIso8601String()]);
        }

        return response()->json(['success' => true, 'data' => ['number' => $doc->number, 'events' => $events->sortByDesc('at')->values()]]);
    }

    /* ---------------------------------------------------------------- helpers */

    private function row(SalesDocument $d, Carbon $today): array
    {
        $c = $d->customer ?? [];
        $det = $d->details ?? [];
        $status = in_array($d->status, self::STATUSES, true) ? $d->status : 'pending';
        $due = $det['payment_due_date'] ?? null;
        $daysLeft = $due ? $today->diffInDays(Carbon::parse($due), false) : null;

        return [
            'id' => $d->id,
            'number' => $d->number,
            'amount' => (float) $d->total,
            'status' => $status,
            'status_date' => $det['status_changed']['date'] ?? ($status !== 'pending' ? optional($d->updated_at)->toDateString() : null),
            'days_left' => $daysLeft === null ? null : (int) round($daysLeft),
            'customer' => [
                'name' => ($c['business_name'] ?? '') ?: ($c['customer_name'] ?? 'Customer'),
                'contact' => ($c['business_name'] ?? '') ? ($c['customer_name'] ?? null) : null,
                'account_number' => ($c['account_number'] ?? '') ?: null,
                'address' => \App\Support\AddressLines::from((string) ($c['address'] ?? '')),
                'email' => $c['email'] ?? null,
            ],
            'estimate_date' => $det['estimate_date'] ?? optional($d->created_at)->toDateString(),
            'due_date' => $due,
            'payment_terms' => $det['payment_terms'] ?? null,
            'fulfillment' => $det['fulfillment_method'] ?? null,
            'completion_date' => ($det['estimated_completion_date'] ?? '') ?: null,
            'items' => collect($d->items ?? [])->map(fn ($i) => ['name' => (string) ($i['name'] ?? ''), 'image' => $this->itemImage($i['image'] ?? null)])->values(),
            'converted_invoice' => $det['converted_invoice'] ?? null,
            'can' => [
                'edit' => $status !== 'approved' && empty($det['converted_invoice']),
                'convert' => $status === 'approved' && empty($det['converted_invoice']),
                'delete' => empty($det['converted_invoice']),
                'change_status' => empty($det['converted_invoice']),
            ],
        ];
    }

    /** Saved item picture. Files of the website's own /images folder were saved with a /storage/ prefix they do not have. */
    private function itemImage(?string $url): ?string
    {
        $url = trim((string) $url);
        if (preg_match('#/storage/+(images/.+)$#', $url, $m) && ! Storage::disk('public')->exists($m[1])) {
            return '/' . $m[1];
        }

        return $url !== '' ? $url : null;
    }

    private function termDays(string $terms): int
    {
        return \App\Services\AdminFormOptions::termDays($terms);
    }

    private function estimate($id): SalesDocument
    {
        return SalesDocument::query()->where('type', 'estimate')->find((int) $id)
            ?? throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['success' => false, 'gone' => true, 'message' => 'This estimate no longer exists. It may have been deleted in another tab. The list has been refreshed.'], 404));
    }
}
