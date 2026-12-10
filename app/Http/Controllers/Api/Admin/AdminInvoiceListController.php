<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\SalesDocument;
use App\Services\OrderStatusService;
use App\Support\OrderStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin "Invoice List" (Sales & CRM): every invoice in one list.
 *  - Sales invoices made with the Invoice Builder (sales_documents, type invoice).
 *  - Order invoices: one per store order (INV-<order number>), drawn from the order itself.
 * Stats count every invoice; the Financial Overview is for one year (by invoice date).
 */
class AdminInvoiceListController extends Controller
{
    private const PAID_PAYMENTS = ['paid', 'partially_refunded', 'complimentary', 'free'];

    private const VOID_PAYMENTS = ['voided', 'void'];

    public function index(Request $request)
    {
        $today = Carbon::today();
        $rows = $this->salesRows($today)->concat($this->orderRows($today))
            ->sortByDesc(fn ($r) => ($r['invoice_date'] ?? '') . '|' . str_pad((string) $r['id'], 10, '0', STR_PAD_LEFT))
            ->values();

        $stats = [
            'total' => $rows->count(),
            'unpaid' => $rows->whereIn('status', ['unpaid', 'overdue'])->count(),
            'paid' => $rows->whereIn('status', ['paid', 'refunded'])->count(),
            'cancelled' => $rows->where('status', 'cancelled')->count(),
        ];

        $years = $rows->map(fn ($r) => $r['invoice_date'] ? (int) substr($r['invoice_date'], 0, 4) : null)->filter()
            ->push((int) $today->year)->unique()->sortDesc()->values();
        $year = (int) $request->query('year', $today->year) ?: (int) $today->year;

        $filtered = $rows;
        $status = (string) $request->query('status', 'all');
        if ($status === 'unpaid') {
            $filtered = $filtered->whereIn('status', ['unpaid', 'overdue']);
        } elseif ($status === 'paid') {
            $filtered = $filtered->whereIn('status', ['paid', 'refunded']);
        } elseif (in_array($status, ['overdue', 'cancelled'], true)) {
            $filtered = $filtered->where('status', $status);
        }
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        if ($search !== '') {
            $filtered = $filtered->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                $r['number'], $r['order_number'] ?? '', $r['company']['name'], $r['company']['account_number'] ?? '',
                $r['company']['contact'] ?? '', $r['company']['email'] ?? '', $r['sales_rep'] ?? '', $r['status_label'],
            ])), $search));
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 10)));
        $total = $filtered->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($lastPage, (int) $request->query('page', 1)));

        return response()->json([
            'success' => true,
            'data' => $filtered->values()->slice(($page - 1) * $perPage, $perPage)->values(),
            'meta' => ['current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage, 'total' => $total],
            'stats' => $stats,
            'overview' => $this->overview($rows, $year),
            'years' => $years,
            'year' => $year,
            'order_payment_statuses' => collect(OrderStatus::PAYMENT_LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'sales_payment_methods' => SalesDocumentController::PAYMENT_METHODS,
        ]);
    }

    /* ---------------------------------------------------------------- sales invoice actions */

    /** Change Status of a sales invoice: Paid (with payment details), Unpaid or Cancelled. */
    public function changeSalesStatus(Request $request, $id)
    {
        $doc = $this->salesInvoice($id);
        $data = $request->validate([
            'status' => 'required|in:paid,unpaid,cancelled',
            'paid_date' => 'required_if:status,paid|nullable|date|before_or_equal:today',
            'payment_method' => 'required_if:status,paid|nullable|in:' . implode(',', SalesDocumentController::PAYMENT_METHODS),
            'payment_reference' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:2000',
        ], [
            'paid_date.required_if' => 'Enter the date the payment was received.',
            'paid_date.before_or_equal' => 'The payment date cannot be in the future.',
            'payment_method.required_if' => 'Choose how the invoice was paid.',
        ]);
        if ($data['status'] === $doc->status) {
            return response()->json(['success' => false, 'message' => "This invoice is already {$doc->status}."], 422);
        }

        $details = $doc->details ?? [];
        $actor = $request->user();
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        unset($details['payment'], $details['cancelled']);
        if ($data['status'] === 'paid') {
            $details['payment'] = [
                'paid_date' => $data['paid_date'],
                'method' => $data['payment_method'],
                'reference' => trim((string) ($data['payment_reference'] ?? '')) ?: null,
                'recorded_by' => $actor?->name,
                'recorded_at' => now()->toIso8601String(),
            ];
        } elseif ($data['status'] === 'cancelled') {
            $details['cancelled'] = ['at' => now()->toIso8601String(), 'by' => $actor?->name, 'reason' => $note];
        }
        $labels = ['paid' => 'Paid', 'unpaid' => 'Unpaid', 'cancelled' => 'Cancelled'];
        $details = SalesDocument::withActivity($details, 'status_' . $data['status'], 'Status changed to ' . $labels[$data['status']], $note
            ?? ($data['status'] === 'paid' ? "Paid by {$data['payment_method']} on " . Carbon::parse($data['paid_date'])->format('M j, Y') . '.' : null), $actor);

        $doc->update(['status' => $data['status'], 'details' => $details]);

        return response()->json(['success' => true, 'message' => "Invoice {$doc->number} marked as {$labels[$data['status']]}."]);
    }

    public function duplicateSales(Request $request, $id)
    {
        $src = $this->salesInvoice($id);
        $details = array_diff_key($src->details ?? [], array_flip(['payment', 'cancelled', 'activity']));
        $today = Carbon::today();
        $details['invoice_date'] = $today->toDateString();
        $details['valid_until'] = $today->copy()->addDays($this->termDays($details['payment_terms'] ?? ''))->toDateString();
        $details = SalesDocument::withActivity($details, 'created', 'Invoice created', "Duplicated from {$src->number}.", $request->user());

        $doc = DB::transaction(fn () => SalesDocument::create([
            'type' => 'invoice',
            'number' => app(SalesDocumentController::class)->nextNumber('invoice', true),
            'status' => 'unpaid',
            'user_id' => $src->user_id,
            'order_id' => $src->order_id,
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

        return response()->json(['success' => true, 'message' => "Invoice {$doc->number} created from {$src->number}.", 'data' => ['id' => $doc->id, 'number' => $doc->number]], 201);
    }

    /** A store order's invoice copied into a new sales invoice the admin can then edit. */
    public function duplicateOrder(Request $request, $id)
    {
        $order = EcommerceOrder::query()->with(['items.product', 'user', 'transactions'])->findOrFail((int) $id);
        $sales = app(SalesDocumentController::class);
        $items = $order->items->map(fn ($i) => [
            'product_id' => $i->product_id,
            'name' => (string) $i->product_name,
            'description' => trim(strip_tags((string) ($i->product?->short_description ?? ''))),
            'image' => $i->product?->image_url,
            'qty' => (float) $i->quantity,
            'unit_price' => round((float) $i->unit_price, 2),
            'tax_type' => 'none',
            'line_total' => round((float) $i->quantity * (float) $i->unit_price, 2),
        ])->values()->all();
        if (! $items) {
            return response()->json(['success' => false, 'message' => 'This order has no items to copy.'], 422);
        }

        // Everything the customer paid besides the items: tax, then the order's charge lines
        // (packaging, turnaround, protection, tip, donation...). Any rest goes to "Other Charges".
        $extras = [];
        if (($tax = round((float) $order->tax_amount, 2)) > 0) {
            $extras[] = ['name' => 'Tax', 'amount' => $tax];
        }
        $lines = $order->transactions->reject(fn ($t) => in_array($t->type, ['order', 'shipping'], true) || (float) $t->amount <= 0);
        if ($lines->isNotEmpty()) {
            foreach ($lines as $t) {
                $extras[] = ['name' => mb_substr($t->label ?: ucwords(str_replace('_', ' ', (string) $t->type)), 0, 120), 'amount' => round((float) $t->amount, 2)];
            }
        } else {
            $meta = (array) ($order->metadata ?? []);
            $fromMeta = ['packaging_amount' => 'Packaging', 'turnaround_amount' => 'Turnaround', 'extra_protection_amount' => 'Extra Protection', 'package_insurance_amount' => 'Package Insurance'];
            foreach ($fromMeta as $key => $name) {
                if (($amount = round((float) ($meta[$key] ?? 0), 2)) > 0) {
                    $extras[] = ['name' => $name, 'amount' => $amount];
                }
            }
            foreach (['tip_amount' => 'Tip', 'donation_amount' => 'Donation'] as $col => $name) {
                if (($amount = round((float) $order->{$col}, 2)) > 0) {
                    $extras[] = ['name' => $name, 'amount' => $amount];
                }
            }
        }
        $shipping = round((float) $order->shipping_amount, 2);
        $discount = round((float) $order->discount_amount + (float) $order->membership_discount_amount, 2);
        $itemsTotal = round(array_sum(array_column($items, 'line_total')), 2);
        $rest = round((float) $order->total_amount - ($itemsTotal - $discount + $shipping + array_sum(array_column($extras, 'amount'))), 2);
        if ($rest > 0) {
            $extras[] = ['name' => 'Other Charges', 'amount' => $rest];
        } elseif ($rest < 0) {
            $discount = round(min($itemsTotal, $discount - $rest), 2);
        }
        $totals = $sales->computeTotals($items, $shipping, $extras, 'fixed', $discount, 'items');

        $customer = $order->user ? $sales->customerPayload($order->user) : ['user_id' => null, 'business_name' => '', 'customer_name' => '', 'email' => '', 'phone' => '', 'address' => ''];
        $customer['business_name'] = $customer['business_name'] ?: (string) ($order->company_name ?? '');
        $customer['customer_name'] = $order->customer_name ?: $customer['customer_name'];
        $customer['business_name'] = $customer['business_name'] ?: $customer['customer_name']; // required by the Invoice Builder
        $customer['email'] = $order->customer_email ?: $customer['email'];
        $customer['phone'] = $order->customer_phone ?: $customer['phone'];
        $customer['address'] = $customer['address'] ?: implode(', ', $this->addressLines($order->billing_address ?: $order->shipping_address));
        unset($customer['type'], $customer['payment_terms']);

        $today = Carbon::today();
        $details = [
            'invoice_date' => $today->toDateString(),
            'valid_until' => $today->copy()->addDays(30)->toDateString(),
            'payment_terms' => 'Net 30',
            'fulfillment_method' => $order->pickup_location_id ? 'Local Pickup' : 'Shipping',
            'estimated_completion_date' => optional($order->estimated_delivery_at)->toDateString() ?: $today->copy()->addDays(30)->toDateString(),
            'po_number' => '',
            'source_order_number' => $order->order_number,
        ];
        $details = SalesDocument::withActivity($details, 'created', 'Invoice created', "Duplicated from order invoice INV-{$order->order_number}.", $request->user());

        $doc = DB::transaction(fn () => SalesDocument::create([
            'type' => 'invoice',
            'number' => $sales->nextNumber('invoice', true),
            'status' => 'unpaid',
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'customer' => $customer,
            'details' => $details,
            'items' => $items,
            'charges' => ['shipping' => $shipping, 'extra_charges' => $extras, 'discount_type' => 'fixed', 'discount_value' => $discount, 'tax_type' => 'items'],
            'totals' => $totals,
            'attachments' => [],
            'message' => 'Thank you for your business! Please find your invoice below.',
            'terms' => '',
            'total' => $totals['total'],
            'currency' => $order->currency ?: 'USD',
            'created_by' => $request->user()?->id,
        ]));

        return response()->json(['success' => true, 'message' => "Invoice {$doc->number} created from order {$order->order_number}.", 'data' => ['id' => $doc->id, 'number' => $doc->number]], 201);
    }

    public function destroySales($id)
    {
        $doc = $this->salesInvoice($id);
        if ($doc->status === 'paid') {
            return response()->json(['success' => false, 'message' => 'A paid invoice cannot be deleted. Mark it as unpaid or cancel it first.'], 422);
        }
        $memos = SalesDocument::query()->where('type', 'credit_memo')->where('details->invoice_number', $doc->number)->count();
        if ($memos > 0) {
            return response()->json(['success' => false, 'message' => "This invoice has {$memos} credit memo(s) issued against it and cannot be deleted."], 422);
        }
        $number = $doc->number;
        $doc->delete();

        return response()->json(['success' => true, 'message' => "Invoice {$number} deleted."]);
    }

    /* ---------------------------------------------------------------- history popups */

    public function salesTransactions($id)
    {
        $doc = $this->salesInvoice($id);
        $list = [[
            'date' => $doc->details['invoice_date'] ?? optional($doc->created_at)->toDateString(),
            'type' => 'Invoice Issued',
            'reference' => $doc->number,
            'method' => null,
            'amount' => (float) $doc->total,
            'direction' => 'charge',
            'status' => 'Issued',
        ]];
        if ($p = $doc->details['payment'] ?? null) {
            $list[] = ['date' => $p['paid_date'] ?? null, 'type' => 'Payment Received', 'reference' => $p['reference'] ?? null, 'method' => $p['method'] ?? null, 'amount' => (float) $doc->total, 'direction' => 'payment', 'status' => 'Completed'];
        }
        SalesDocument::query()->where('type', 'credit_memo')->where('details->invoice_number', $doc->number)->orderBy('id')->get()
            ->each(function ($m) use (&$list) {
                $list[] = ['date' => $m->details['credit_date'] ?? optional($m->created_at)->toDateString(), 'type' => 'Credit Memo', 'reference' => $m->number, 'method' => $m->details['reason'] ?? null, 'amount' => (float) $m->total, 'direction' => 'refund', 'status' => ucfirst((string) $m->status)];
            });

        return response()->json(['success' => true, 'data' => ['number' => $doc->number, 'transactions' => $list]]);
    }

    public function salesActivity($id)
    {
        $doc = $this->salesInvoice($id);
        $events = collect($doc->details['activity'] ?? []);
        if (! $events->contains('action', 'created')) {
            $events->prepend(['action' => 'created', 'label' => 'Invoice created', 'note' => null, 'by' => optional(\App\Models\User::find($doc->created_by))->name, 'at' => optional($doc->created_at)->toIso8601String()]);
        }

        return response()->json(['success' => true, 'data' => ['number' => $doc->number, 'events' => $events->reverse()->sortByDesc('at')->values()]]);
    }

    public function orderTransactions($id)
    {
        $order = EcommerceOrder::query()->with('transactions')->findOrFail((int) $id);
        $date = optional($order->order_date ?: $order->created_at)->toDateString();
        $list = $order->transactions->map(fn ($t) => [
            'date' => optional($t->created_at)->toDateString() ?: $date,
            'type' => $t->label ?: ucwords(str_replace('_', ' ', (string) $t->type)),
            'reference' => $t->gateway_reference,
            'method' => $this->methodLabel($t->payment_method ?: $order->payment_method),
            'amount' => (float) $t->amount,
            'direction' => 'payment',
            'status' => ucwords(str_replace('_', ' ', (string) ($t->status ?: 'completed'))),
        ])->values();
        if ($list->isEmpty()) {
            $list->push(['date' => $date, 'type' => 'Order Payment', 'reference' => $order->order_number, 'method' => $this->methodLabel($order->payment_method), 'amount' => (float) $order->total_amount, 'direction' => 'payment', 'status' => OrderStatus::paymentLabel($order->payment_status)]);
        }
        EcommerceReturn::query()->where('order_id', $order->id)->whereNotNull('refunded_at')->get()
            ->each(fn ($r) => $list->push(['date' => optional($r->refunded_at)->toDateString(), 'type' => 'Refund', 'reference' => $r->return_number ?? ('RET-' . $r->id), 'method' => null, 'amount' => (float) $r->refund_amount, 'direction' => 'refund', 'status' => 'Refunded']));

        return response()->json(['success' => true, 'data' => ['number' => 'INV-' . $order->order_number, 'transactions' => $list->values()]]);
    }

    public function orderActivity($id)
    {
        $order = EcommerceOrder::query()->with('statusEvents.user')->findOrFail((int) $id);
        $events = $order->statusEvents->map(function ($ev) use ($order) {
            $p = OrderStatusService::eventPayload($order, $ev);

            return ['action' => $p['status'], 'label' => $p['label'] ?: $p['status_label'], 'note' => $p['note'], 'by' => $p['user_name'], 'at' => $p['created_at']];
        })->values();

        return response()->json(['success' => true, 'data' => ['number' => 'INV-' . $order->order_number, 'events' => $events]]);
    }

    /* ---------------------------------------------------------------- rows */

    private function salesRows(Carbon $today): Collection
    {
        $credits = SalesDocument::query()->where('type', 'credit_memo')->get(['details', 'total'])
            ->groupBy(fn ($m) => (string) ($m->details['invoice_number'] ?? ''))->map(fn ($g) => (float) $g->sum('total'));

        return SalesDocument::query()->where('type', 'invoice')->get()->map(function (SalesDocument $d) use ($today, $credits) {
            $c = $d->customer ?? [];
            $det = $d->details ?? [];
            $due = $det['valid_until'] ?? null;
            $status = in_array($d->status, ['paid', 'cancelled'], true) ? $d->status : 'unpaid';
            [$status, $days] = $this->dueState($status, $due, $today);
            $address = $this->splitAddress((string) ($c['address'] ?? ''));
            $total = (float) $d->total;

            return [
                'key' => 'sales-' . $d->id,
                'source' => 'sales',
                'id' => $d->id,
                'order_id' => $d->order_id,
                'order_number' => $det['source_order_number'] ?? null,
                'number' => $d->number,
                'company' => [
                    'name' => ($c['business_name'] ?? '') ?: ($c['customer_name'] ?? 'Customer'),
                    'is_business' => (bool) ($c['business_name'] ?? ''),
                    'contact' => ($c['business_name'] ?? '') ? ($c['customer_name'] ?? null) : null,
                    'account_number' => ($c['account_number'] ?? '') ?: null,
                    'address' => $address,
                    'email' => $c['email'] ?? null,
                ],
                'invoice_date' => $det['invoice_date'] ?? optional($d->created_at)->toDateString(),
                'due_date' => $due,
                'payment_terms' => $det['payment_terms'] ?? null,
                'sales_rep' => $det['sales_rep_name'] ?? null,
                'payment_method' => $det['payment']['method'] ?? null,
                'amount' => $total,
                'amount_paid' => $d->status === 'paid' ? $total : 0.0,
                'balance_due' => $status === 'unpaid' || $status === 'overdue' ? $total : 0.0,
                'refunded' => (float) ($credits[$d->number] ?? 0),
                'due_label' => $this->dueLabel($status, $days),
                'status' => $status,
                'status_label' => ucfirst($status),
                'last_activity' => $this->lastActivity($status, $days, $det['payment']['paid_date'] ?? null, isset($det['cancelled']['at']) ? substr($det['cancelled']['at'], 0, 10) : optional($d->updated_at)->toDateString(), $det['invoice_date'] ?? optional($d->created_at)->toDateString()),
                'can' => ['edit' => $d->status !== 'paid' && $d->status !== 'cancelled', 'delete' => $d->status !== 'paid', 'change_status' => true],
            ];
        });
    }

    private function orderRows(Carbon $today): Collection
    {
        $orders = EcommerceOrder::query()
            ->with(['transactions', 'user:id,name,email,business_name,address,role,customer_account_number', 'statusEvents' => fn ($q) => $q->whereIn('status', ['payment_paid', 'cancelled', 'payment_voided'])->select('id', 'order_id', 'status', 'created_at')])
            ->where(fn ($q) => $q->whereNull('is_replacement')->orWhere('is_replacement', false))
            ->get();
        $refunds = EcommerceReturn::query()->whereNotNull('refunded_at')->whereIn('order_id', $orders->pluck('id'))
            ->get(['order_id', 'refund_amount', 'refunded_at'])->groupBy('order_id');

        return $orders->map(function (EcommerceOrder $o) use ($today, $refunds) {
            $payment = strtolower((string) $o->payment_status);
            $orderStatus = OrderStatus::normalize((string) $o->status);
            $date = optional($o->order_date ?: $o->created_at)->toDateString();
            $refunded = (float) ($refunds->get($o->id)?->sum('refund_amount') ?? 0);
            $isCancelled = $orderStatus === OrderStatus::CANCELLED || in_array($payment, self::VOID_PAYMENTS, true);
            if ($isCancelled && ! in_array($payment, ['paid', 'refunded', 'partially_refunded'], true)) {
                $status = 'cancelled';
            } elseif ($payment === 'refunded') {
                $status = 'refunded';
            } elseif (in_array($payment, self::PAID_PAYMENTS, true)) {
                $status = 'paid';
            } else {
                $status = $payment === 'payment_overdue' ? 'overdue' : 'unpaid';
            }
            [$status, $days] = $this->dueState($status, $date, $today);
            $paidAt = optional($o->statusEvents->where('status', 'payment_paid')->sortByDesc('created_at')->first()?->created_at)->toDateString() ?: $date;
            $cancelledAt = optional($o->statusEvents->whereIn('status', ['cancelled', 'payment_voided'])->sortByDesc('created_at')->first()?->created_at)->toDateString() ?: optional($o->updated_at)->toDateString();
            if ($status === 'refunded') {
                $refundAt = $refunds->get($o->id)?->max('refunded_at') ?: $o->updated_at;
                $last = ['title' => 'Last Activity', 'label' => 'Refunded on ' . Carbon::parse($refundAt)->format('M j, Y'), 'tone' => 'purple'];
            } else {
                $last = $this->lastActivity($status, $days, $paidAt, $cancelledAt, $date);
            }
            $business = (string) ($o->company_name ?: $o->user?->business_name ?: '');
            $name = (string) ($o->customer_name ?: $o->user?->name ?: 'Customer');
            $total = (float) $o->total_amount;
            // Paid so far: the whole total once paid; otherwise completed payment transactions (partial payment).
            $paidSoFar = in_array($status, ['paid', 'refunded'], true) ? $total : round((float) $o->transactions
                ->filter(fn ($t) => ! str_contains(strtolower((string) $t->type), 'refund') && in_array(strtolower((string) ($t->status ?: 'completed')), ['completed', 'succeeded', 'success', 'paid', 'captured'], true))
                ->sum('amount'), 2);

            return [
                'key' => 'order-' . $o->id,
                'source' => 'order',
                'id' => $o->id,
                'order_id' => $o->id,
                'order_number' => $o->order_number,
                'number' => 'INV-' . $o->order_number,
                'company' => [
                    'name' => $business ?: $name,
                    'is_business' => (bool) $business,
                    'contact' => $business ? $name : null,
                    'account_number' => $o->user?->customer_account_number ?: null,
                    'address' => $this->addressLines($o->billing_address ?: $o->shipping_address),
                    'email' => $o->customer_email ?: $o->user?->email,
                ],
                'invoice_date' => $date,
                'due_date' => $date,
                'payment_terms' => 'Due on Receipt',
                'sales_rep' => null,
                'payment_method' => $this->methodLabel($o->payment_method),
                'payment_status' => $payment ?: 'unpaid',
                'amount' => $total,
                'amount_paid' => $paidSoFar,
                'balance_due' => $status === 'unpaid' || $status === 'overdue' ? max(0.0, round($total - $paidSoFar, 2)) : 0.0,
                'refunded' => $refunded,
                'due_label' => $this->dueLabel($status, $days),
                'status' => $status,
                'status_label' => ucfirst($status),
                'last_activity' => $last,
                'can' => ['edit' => true, 'delete' => false, 'change_status' => ! $o->is_replacement],
            ];
        });
    }

    /** Unpaid past the due date becomes overdue; returns [status, days overdue (+) or until due (-)]. */
    private function dueState(string $status, ?string $due, Carbon $today): array
    {
        if (! in_array($status, ['unpaid', 'overdue'], true) || ! $due) {
            return [$status, null];
        }
        $diff = (int) Carbon::parse($due)->startOfDay()->diffInDays($today, false);

        return [$diff > 0 || $status === 'overdue' ? 'overdue' : 'unpaid', $diff];
    }

    /** Text beside the Unpaid pill: "Due in 9 days" / "Due today". */
    private function dueLabel(string $status, ?int $days): ?string
    {
        if ($status !== 'unpaid' || $days === null) {
            return null;
        }

        return $days === 0 ? 'Due today' : 'Due in ' . abs($days) . ' day' . (abs($days) === 1 ? '' : 's');
    }

    private function lastActivity(string $status, ?int $days, ?string $paidDate, ?string $cancelledDate, ?string $createdDate = null): array
    {
        return match ($status) {
            'paid' => ['title' => 'Last Activity', 'label' => 'Paid on ' . ($paidDate ? Carbon::parse($paidDate)->format('M j, Y') : '—'), 'tone' => 'green'],
            'cancelled' => ['title' => 'Last Activity', 'label' => 'Cancelled on ' . ($cancelledDate ? Carbon::parse($cancelledDate)->format('M j, Y') : '—'), 'tone' => 'slate'],
            'overdue' => ['title' => 'Due Indicator', 'label' => $days > 0 ? 'Overdue by ' . $days . ' day' . ($days === 1 ? '' : 's') : 'Overdue', 'tone' => 'red'],
            default => ['title' => 'Last Activity', 'label' => 'Created on ' . ($createdDate ? Carbon::parse($createdDate)->format('M j, Y') : '—'), 'tone' => 'green'],
        };
    }

    private function overview(Collection $rows, int $year): array
    {
        $inYear = $rows->filter(fn ($r) => $r['invoice_date'] && (int) substr($r['invoice_date'], 0, 4) === $year && $r['status'] !== 'cancelled');
        $invoiced = round($inYear->sum('amount'), 2);
        $unpaid = round($inYear->sum('balance_due'), 2);
        $paid = round($inYear->whereIn('status', ['paid', 'refunded'])->sum('amount'), 2);
        $refunded = round($inYear->sum('refunded'), 2);

        return ['total_invoiced' => $invoiced, 'total_unpaid' => $unpaid, 'total_paid' => $paid, 'total_refunded' => $refunded];
    }

    private function addressLines($raw): array
    {
        if (is_string($raw) && str_starts_with(trim($raw), '{')) {
            $raw = json_decode($raw, true);
        }
        if (is_array($raw)) {
            $line1 = trim(implode(', ', array_filter([$raw['street'] ?? $raw['address_line1'] ?? $raw['address'] ?? $raw['line1'] ?? null, $raw['suite'] ?? $raw['address_line2'] ?? $raw['line2'] ?? null])));
            $state = trim(($raw['state'] ?? '') . ' ' . ($raw['zip'] ?? $raw['postal_code'] ?? $raw['zip_code'] ?? ''));
            $line2 = trim(implode(', ', array_filter([$raw['city'] ?? null, $state ?: null])));

            return array_values(array_filter([$line1, $line2]));
        }

        return $this->splitAddress((string) $raw);
    }

    /** "123 Market St, Suite 500, New York, NY 10001" -> street part / city part. */
    private function splitAddress(string $address): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\n]/', $address))));
        if (count($parts) <= 2) {
            return $parts;
        }

        return [implode(', ', array_slice($parts, 0, -2)), implode(', ', array_slice($parts, -2))];
    }

    private function methodLabel(?string $m): ?string
    {
        $k = strtolower(trim((string) $m));
        $map = ['stripe' => 'Credit Card', 'card' => 'Credit Card', 'credit_card' => 'Credit Card', 'paypal' => 'PayPal', 'wallet' => 'Wallet', 'mecarvi_cash' => 'Mecarvi Cash',
            'gift_card' => 'Gift Card', 'voucher' => 'Voucher', 'financing' => 'Financing', 'bank_transfer' => 'Bank Transfer', 'ach' => 'ACH Transfer', 'cod' => 'Cash on Delivery'];

        return $k === '' ? null : ($map[$k] ?? ucwords(str_replace(['_', '-'], ' ', (string) $m)));
    }

    private function termDays(string $terms): int
    {
        return preg_match('/(\d+)/', $terms, $m) ? (int) $m[1] : 0;
    }

    private function salesInvoice($id): SalesDocument
    {
        return SalesDocument::query()->where('type', 'invoice')->find((int) $id)
            ?? throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['success' => false, 'gone' => true, 'message' => 'This invoice no longer exists. It may have been deleted in another tab. The list has been refreshed.'], 404));
    }
}
