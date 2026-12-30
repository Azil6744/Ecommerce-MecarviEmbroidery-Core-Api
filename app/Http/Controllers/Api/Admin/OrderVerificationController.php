<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\OrderRuleException;
use App\Http\Controllers\Api\Concerns\ChecksStaffPermission;
use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderVerification;
use App\Services\OrderStatusChangeService;
use App\Services\OrderVerificationService;
use App\Services\RefundEmails;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class OrderVerificationController extends Controller
{
    use ChecksStaffPermission;

    private const GROUPS = [
        'pending' => ['pending', 'pending_documents', 'action_required', 'reviewing', 'submitted', 'under_review'],
        'verified' => ['verified', 'cleared', 'completed'],
        'needs_attention' => ['declined', 'expired'],
    ];

    public function __construct()
    {
        $this->guardStaff(['view-orders', 'orders-management'], ['manage-order-proofs-verification'], ['index', 'show']);
    }

    private function find($id): EcommerceOrderVerification
    {
        $clean = ltrim((string) $id, '#');
        $found = EcommerceOrderVerification::where(function ($q) use ($clean) {
            $q->whereIn('order_number', [$clean, '#' . $clean]);
            if (ctype_digit($clean)) {
                $q->orWhere('id', (int) $clean);
            }
        })->latest('id')->first();
        if (! $found) {
            throw new OrderRuleException('Verification request not found.', 404);
        }

        return $found;
    }

    /** Runs a change on a locked, current record that is still in one of the allowed statuses. */
    private function change($id, array $allowed, string $doing, callable $work): EcommerceOrderVerification
    {
        return DB::transaction(function () use ($id, $allowed, $doing, $work) {
            $v = EcommerceOrderVerification::whereKey($this->find($id)->id)->lockForUpdate()->first();
            if (! in_array($v->status, $allowed, true)) {
                throw new OrderRuleException("Cannot {$doing} a verification that is \"" . str_replace('_', ' ', (string) $v->status) . '".');
            }
            $work($v);

            return $v;
        });
    }

    private function done(EcommerceOrderVerification $v, string $message)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => OrderVerificationService::adminPayload($v->fresh())]);
    }

    public function index(Request $request)
    {
        $query = EcommerceOrderVerification::with(['order.items.product', 'user']);
        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            $query->whereIn('status', self::GROUPS[$status] ?? [$status]);
        }
        if ($request->filled('search')) {
            $search = '%' . strtolower(trim((string) $request->input('search'))) . '%';
            $query->where(function ($q) use ($search) {
                foreach (['order_number', 'flag_reason', 'reason_text', 'product_name'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$search]);
                }
                $q->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$search])->orWhereRaw('LOWER(email) LIKE ?', [$search]));
            });
        }
        if ($request->filled('risk_level')) {
            $query->where('risk_level', $request->input('risk_level'));
        }

        $page = $query->latest()->paginate(max(1, min(200, (int) $request->input('per_page', 15))));
        $counts = EcommerceOrderVerification::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $sum = fn (string $group) => (int) collect(self::GROUPS[$group])->sum(fn ($s) => $counts[$s] ?? 0);

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn ($v) => OrderVerificationService::adminPayload($v)),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'stats' => [
                'total' => (int) $counts->sum(),
                'pending' => $sum('pending'),
                'verified' => $sum('verified'),
                'needs_attention' => $sum('needs_attention'),
            ],
        ]);
    }

    public function show($id)
    {
        return response()->json(['success' => true, 'data' => OrderVerificationService::adminPayload($this->find($id))]);
    }

    /** Start a verification and put the order on hold. */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_number' => 'required|string|max:100',
            'risk_level' => 'nullable|string|in:high,medium,low',
            'flag_reason' => 'nullable|string|max:255',
            'reason_text' => 'nullable|string|max:3000',
            'required_documents' => 'nullable|array|max:20',
            'required_documents.*' => 'string|max:150|distinct:ignore_case',
            'allow_partial' => 'nullable|boolean',
            'allowPartial' => 'nullable|boolean',
            'deadline_days' => 'nullable|integer|min:1|max:90',
        ]);

        $clean = ltrim(trim($validated['order_number']), '#');
        $order = EcommerceOrder::with('items.product')->whereIn('order_number', [$clean, '#' . $clean])->first();
        if (! $order && ctype_digit($clean)) {
            $order = EcommerceOrder::with('items.product')->find((int) $clean);
        }
        if (! $order) {
            throw new OrderRuleException('Order not found.', 404);
        }

        $documents = array_values($validated['required_documents'] ?? []) ?: ['Payment Card (Front & Back)'];
        $item = $order->items->first();
        $options = collect(is_array($item?->product_options) ? $item->product_options : [])->filter(fn ($v) => is_scalar($v) && $v !== '')->values();
        $actor = $request->user()?->name ?: 'Admin';

        $v = DB::transaction(function () use ($request, $validated, $order, $documents, $item, $options, $actor) {
            $order = EcommerceOrder::whereKey($order->id)->lockForUpdate()->first();
            OrderVerificationService::assertCanStart($order);
            if (EcommerceOrderVerification::where('order_id', $order->id)->whereIn('status', OrderVerificationService::OPEN)->exists()) {
                throw new OrderRuleException('This order already has an open verification. Use "Request more documents" on it.');
            }
            $v = EcommerceOrderVerification::create([
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'user_id' => $order->user_id,
                'site_slug' => $request->input('site_slug', 'embroidery'),
                'risk_level' => $validated['risk_level'] ?? 'medium',
                'flag_reason' => ($validated['flag_reason'] ?? null) ?: 'Admin requested identity verification.',
                'reason_title' => 'Why do I need to verify my order?',
                'reason_text' => ($validated['reason_text'] ?? null) ?: 'Please submit the requested documents to continue order processing.',
                'status' => 'action_required',
                'deadline_at' => Carbon::now()->addDays((int) ($validated['deadline_days'] ?? 3)),
                'total_amount' => $order->total_amount,
                'payment_method' => $order->payment_method ?: 'Card',
                'product_name' => $item?->product_name ?: 'Custom Order',
                'product_specs' => $options->implode(' • ') ?: 'Standard Customization',
                'item_count' => $order->items()->sum('quantity'),
                'product_image' => $item?->product?->image_url,
                'required_documents' => $documents,
                'allow_partial' => (bool) ($validated['allow_partial'] ?? $validated['allowPartial'] ?? true),
                'submitted_documents' => array_map(fn ($name, $i) => OrderVerificationService::placeholder($name, 'req_' . ($i + 1)), $documents, array_keys($documents)),
                'internal_notes' => [],
                'timeline' => [],
            ]);
            $v->update([
                'timeline' => OrderVerificationService::timeline($v, 'Verification Request Sent'),
                'internal_notes' => OrderVerificationService::notes($v, 'Verification requested. ' . $v->flag_reason, $actor),
            ]);
            OrderVerificationService::hold($order);
            $order->recordStatusEvent('pending_verification', 'Order on hold for verification', $v->reason_text);

            return $v;
        });

        OrderVerificationService::notify($v, 'order_verification_required', "Verification needed for {$v->order_number}", $v->reason_text . ' Please upload: ' . implode(', ', $documents) . '.');

        return $this->done($v, 'Verification request saved and sent successfully.');
    }

    /** Mark as being reviewed. Every other status has its own action. */
    public function updateStatus(Request $request, $id)
    {
        $request->validate(['status' => 'required|in:under_review']);
        $v = $this->change($id, OrderVerificationService::OPEN, 'review', fn ($v) => $v->update([
            'status' => 'under_review',
            'internal_notes' => OrderVerificationService::notes($v, 'Review started.', $request->user()?->name),
        ]));

        return $this->done($v, 'Verification is under review.');
    }

    public function approve(Request $request, $id)
    {
        $validated = $request->validate(['override_reason' => 'nullable|string|max:1000']);
        $actor = $request->user()?->name ?: 'Admin';
        $override = trim((string) ($validated['override_reason'] ?? ''));

        $v = $this->change($id, array_merge(OrderVerificationService::OPEN, ['expired']), 'approve', function ($v) use ($actor, $override) {
            $missing = OrderVerificationService::missing($v);
            if ($missing && $override === '') {
                throw new OrderRuleException('Not all required documents were received: ' . implode(', ', $missing) . '. Give a reason to approve without them.');
            }
            $v->update([
                'status' => 'verified',
                'verified_at' => Carbon::now(),
                'submitted_documents' => array_map(
                    fn ($doc) => ($doc['status'] ?? '') === 'submitted' ? array_merge($doc, ['status' => 'verified']) : $doc,
                    (array) ($v->submitted_documents ?? [])
                ),
                'timeline' => OrderVerificationService::timeline($v, 'Verification Approved'),
                'internal_notes' => OrderVerificationService::notes($v, 'Approved.' . ($missing ? ' Without: ' . implode(', ', $missing) . ". Reason: {$override}" : ''), $actor),
            ]);
            if ($v->order) {
                $v->order->recordStatusEvent('verification_approved', 'Order verification approved');
                OrderVerificationService::release($v->order);
            }
        });
        OrderVerificationService::notify($v, 'order_verification_approved', "Verification approved for {$v->order_number}", 'Thank you. Your order has been verified and continues.');

        return $this->done($v, 'Order verification approved successfully.');
    }

    /** Final. The order is cancelled; what was paid waits in Refund Requests. */
    public function decline(Request $request, $id)
    {
        $validated = $request->validate(['decline_reason' => 'required|string|max:1000'], ['decline_reason.required' => 'A decline reason is mandatory.']);
        $actor = $request->user()?->name ?: 'Admin';

        $cancelled = false;

        $v = $this->change($id, array_merge(OrderVerificationService::OPEN, ['expired']), 'decline', function ($v) use ($validated, $actor, $request, &$cancelled) {
            $v->update([
                'status' => 'declined',
                'declined_at' => Carbon::now(),
                'decline_reason' => $validated['decline_reason'],
                'timeline' => OrderVerificationService::timeline($v, 'Decision Made (Declined)'),
                'internal_notes' => OrderVerificationService::notes($v, 'Declined (final). Reason: ' . $validated['decline_reason'], $actor),
            ]);
            if ($v->order) {
                OrderVerificationService::hold($v->order);
                $v->order->recordStatusEvent('verification_declined', 'Order verification declined', $validated['decline_reason']);
                $cancelled = app(OrderStatusChangeService::class)->cancelDeclined($v->order, $validated['decline_reason'], $request, $request->user());
            }
        });
        OrderVerificationService::notify($v, 'order_verification_declined', "Verification declined for {$v->order_number}", $validated['decline_reason'], ['decline_reason' => $validated['decline_reason']]);

        $refund = $cancelled ? (((array) $v->order->fresh()->metadata)['cancellation'] ?? []) : [];
        if ($cancelled && empty($refund['refund_request'])) {
            RefundEmails::cancelled($v->order->fresh()); // gift cards and vouchers went back at once
        }

        return $this->done($v, match (true) {
            ! $cancelled => 'Verification declined. The order was already ' . strtolower(OrderStatus::label($v->order?->status)) . ', so it was not cancelled.',
            ! empty($refund['refund_request']) => 'Verification declined and the order was cancelled. The refund of $' . number_format((float) $refund['refund_amount'], 2) . ' is waiting in Refund Requests.',
            default => 'Verification declined and the order was cancelled.',
        });
    }

    /** Ask for more documents. What was already uploaded, and all notes, are kept. */
    public function requestAdditional(Request $request, $id)
    {
        $validated = $request->validate([
            'requested_documents' => 'required|array|min:1|max:20',
            'requested_documents.*' => 'string|max:150|distinct:ignore_case',
            'reason_text' => 'nullable|string|max:3000',
            'note' => 'nullable|string|max:1000',
            'deadline_days' => 'nullable|integer|min:1|max:90',
            'allow_partial' => 'nullable|boolean',
        ]);
        $actor = $request->user()?->name ?: 'Admin';
        $reason = ($validated['reason_text'] ?? null) ?: 'After reviewing your response, we need additional documents to complete the verification.';

        $v = $this->change($id, array_merge(OrderVerificationService::OPEN, ['expired']), 'request more documents for', function ($v) use ($validated, $actor, $reason) {
            $asked = $validated['requested_documents'];
            $lower = array_map('strtolower', $asked);
            // Asking again for a document means the one received was not good enough.
            $documents = array_map(
                fn ($doc) => in_array(strtolower((string) ($doc['category'] ?? '')), $lower, true) && ($doc['status'] ?? '') === 'submitted'
                    ? array_merge($doc, ['status' => 'rejected']) : $doc,
                (array) ($v->submitted_documents ?? [])
            );
            $waiting = collect($documents)->whereIn('status', ['pending', 'rejected'])->map(fn ($d) => strtolower((string) ($d['category'] ?? $d['name'] ?? '')))->all();
            foreach ($asked as $i => $name) {
                if (! in_array(strtolower($name), $waiting, true)) {
                    $documents[] = OrderVerificationService::placeholder($name, 'req_' . time() . "_{$i}");
                }
            }
            $required = collect((array) ($v->required_documents ?? []))->merge($asked)->unique(fn ($n) => strtolower($n))->values()->all();
            $v->update([
                'status' => 'action_required',
                'reason_title' => 'We Need More Information',
                'reason_text' => $reason,
                'required_documents' => $required,
                'submitted_documents' => array_values($documents),
                'allow_partial' => $validated['allow_partial'] ?? $v->allow_partial,
                'deadline_at' => Carbon::now()->addDays((int) ($validated['deadline_days'] ?? 3)),
                'timeline' => OrderVerificationService::timeline($v, 'Additional Documents Requested'),
                'internal_notes' => OrderVerificationService::notes($v, 'Requested: ' . implode(', ', $asked) . '. ' . ($validated['note'] ?? ''), $actor),
            ]);
            $v->order?->recordStatusEvent('verification_more_info', 'Additional verification documents requested', $reason);
        });
        OrderVerificationService::notify(
            $v,
            'order_verification_more_info',
            "More documents needed for {$v->order_number}",
            $reason . ' Please upload: ' . implode(', ', $validated['requested_documents']) . '.',
            ['notes' => $reason, 'required_documents' => implode(', ', $validated['requested_documents']), 'requested_documents' => $validated['requested_documents'], 'review_note' => $validated['reason_text'] ?? '']
        );

        return $this->done($v, 'Additional documents requested from customer.');
    }

    public function addNote(Request $request, $id)
    {
        $validated = $request->validate(['note' => 'required|string|max:2000']);
        $v = $this->find($id);
        $v->update(['internal_notes' => OrderVerificationService::notes($v, $validated['note'], 'Admin Note - ' . ($request->user()?->name ?: 'Admin'))]);
        $v->order?->logActivity('verification_note', 'Verification Note Added', $validated['note'], true);

        return $this->done($v, 'Internal note added.');
    }

    public function destroy()
    {
        throw new OrderRuleException('Verification records cannot be deleted.', 403);
    }
}
