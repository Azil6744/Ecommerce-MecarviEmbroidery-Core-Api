<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\User;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Admin Sales & CRM builders (admin panel only, not shown in the user/business panels):
 * Invoice Builder, Estimate Builder and Issue Credit Memo.
 * Totals are always recomputed here from the items; the client values are only a preview.
 */
class SalesDocumentController extends Controller
{
    public const TAX_TYPES = [
        ['value' => 'none', 'label' => 'No Tax (0%)', 'short' => 'No Tax', 'rate' => 0],
        ['value' => 'vat12', 'label' => 'VAT (12%)', 'short' => 'VAT 12%', 'rate' => 12],
        ['value' => 'sales8', 'label' => 'Sales Tax (8%)', 'short' => 'Sales Tax 8%', 'rate' => 8],
        ['value' => 'gst5', 'label' => 'GST (5%)', 'short' => 'GST 5%', 'rate' => 5],
    ];

    public const PAYMENT_TERMS = ['Due on Receipt', 'Net 7', 'Net 15', 'Net 30', 'Net 45', 'Net 60'];

    public const FULFILLMENT_METHODS = ['Shipping', 'Local Pickup', 'Local Delivery', 'Digital Delivery'];

    public const CREDIT_REASONS = ['Product Return', 'Damaged Item', 'Wrong Item Sent', 'Pricing Adjustment', 'Service Issue', 'Goodwill Credit', 'Other'];

    public const MAX_KB = 10240;

    public const FILE_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg'];

    /** Recent documents, e.g. a customer's invoices for the credit memo "Invoice Number" select. */
    public function index(Request $request)
    {
        $query = SalesDocument::query()->orderByDesc('id');
        if (in_array($request->query('type'), SalesDocument::TYPES, true)) {
            $query->where('type', $request->query('type'));
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->limit(100)->get()->map(fn (SalesDocument $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'number' => $d->number,
                'status' => $d->status,
                'order_id' => $d->order_id,
                'customer_name' => ($d->customer['business_name'] ?? '') ?: ($d->customer['customer_name'] ?? null),
                'date' => $d->details['invoice_date'] ?? $d->details['estimate_date'] ?? $d->details['credit_date'] ?? null,
                'due_date' => $d->details['valid_until'] ?? $d->details['payment_due_date'] ?? $d->details['expiration_date'] ?? null,
                'total' => (float) $d->total,
                'created_at' => optional($d->created_at)->toIso8601String(),
            ]),
        ]);
    }

    /** Invoice / Estimate / Credit Memo Details pages. */
    public function show($id)
    {
        $doc = SalesDocument::query()->findOrFail((int) $id);
        $data = $doc->toArray();
        $data['attachments'] = collect($doc->attachments ?? [])->map(fn ($a) => $a + ['url' => Storage::disk('public')->url($a['path'])])->values()->all();
        $data['tax_types'] = self::TAX_TYPES;
        $data['payment_methods'] = self::PAYMENT_METHODS;
        if ($doc->type === 'credit_memo' && $doc->order) {
            // Live order status; the stored one is what it was when the memo was issued.
            $data['details']['order_status'] = OrderStatus::label($doc->order->status);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public const PAYMENT_METHODS = ['Cash', 'Check', 'Bank Transfer', 'Credit Card', 'Debit Card', 'PayPal', 'Other'];

    /** Invoice Details "Mark as Paid" / "Mark as Unpaid". Only invoices have a payment status. */
    public function updatePaymentStatus(Request $request, $id)
    {
        $doc = SalesDocument::query()->findOrFail((int) $id);
        if ($doc->type !== 'invoice') {
            return response()->json(['success' => false, 'message' => 'Only invoices can be marked as paid.'], 422);
        }

        $data = $request->validate([
            'status' => 'required|in:paid,unpaid',
            'paid_date' => 'required_if:status,paid|nullable|date|before_or_equal:today',
            'payment_method' => 'required_if:status,paid|nullable|in:' . implode(',', self::PAYMENT_METHODS),
            'payment_reference' => 'nullable|string|max:120',
        ], [
            'paid_date.required_if' => 'Enter the date the payment was received.',
            'paid_date.before_or_equal' => 'The payment date cannot be in the future.',
            'payment_method.required_if' => 'Choose how the invoice was paid.',
        ]);

        if ($data['status'] === $doc->status) {
            return response()->json(['success' => false, 'message' => 'This invoice is already ' . $doc->status . '.'], 422);
        }

        $details = $doc->details ?? [];
        if ($data['status'] === 'paid') {
            $details['payment'] = [
                'paid_date' => $data['paid_date'],
                'method' => $data['payment_method'],
                'reference' => trim((string) ($data['payment_reference'] ?? '')) ?: null,
                'recorded_by' => optional($request->user())->name,
                'recorded_at' => now()->toIso8601String(),
            ];
        } else {
            unset($details['payment']);
        }

        $details = SalesDocument::withActivity($details, 'status_' . $data['status'], 'Status changed to ' . ucfirst($data['status']),
            $data['status'] === 'paid' ? "Paid by {$data['payment_method']} on " . date('M j, Y', strtotime($data['paid_date'])) . '.' : null, $request->user());
        $doc->update(['status' => $data['status'], 'details' => $details]);

        return response()->json([
            'success' => true,
            'message' => "Invoice {$doc->number} marked as {$data['status']}.",
            'data' => ['status' => $doc->status, 'details' => $doc->details],
        ]);
    }

    public function options(Request $request)
    {
        $type = in_array($request->query('type'), SalesDocument::TYPES, true) ? $request->query('type') : 'invoice';

        $reps = User::query()
            ->whereNotIn('role', ['customer', 'business'])
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name'])
            ->map(fn ($u) => ['value' => (string) $u->id, 'label' => $u->name]);

        return response()->json([
            'success' => true,
            'data' => [
                'next_number' => $this->nextNumber($type),
                'tax_types' => self::TAX_TYPES,
                'payment_terms' => self::PAYMENT_TERMS,
                'fulfillment_methods' => self::FULFILLMENT_METHODS,
                'credit_reasons' => self::CREDIT_REASONS,
                'payment_methods' => self::PAYMENT_METHODS,
                'sales_reps' => $reps,
                'max_file_kb' => self::MAX_KB,
                'file_types' => self::FILE_EXT,
            ],
        ]);
    }

    public function customers(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';

        $users = User::query()
            ->whereIn('role', ['customer', 'business'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', $like, $term)
                ->orWhere('email', $like, $term)
                ->orWhere('business_name', $like, $term)
                ->orWhere('customer_account_number', $like, $term)
                ->orWhere('phone', $like, $term)))
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json(['success' => true, 'data' => $users->map(fn (User $u) => $this->customerPayload($u))]);
    }

    public function products(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';

        $products = Product::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', $like, $term)->orWhere('sku', $like, $term)))
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'sku', 'short_description', 'description', 'price', 'sale_price', 'images']);

        return response()->json([
            'success' => true,
            'data' => $products->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'description' => trim(strip_tags((string) ($p->short_description ?: ''))),
                'price' => $p->effectiveUnitPrice(),
                'image' => $p->image_url,
            ]),
        ]);
    }

    /** A customer's orders for the credit memo "Related Order Number" select. */
    public function customerOrders($userId)
    {
        $orders = EcommerceOrder::query()
            ->where('user_id', (int) $userId)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'order_number', 'order_date', 'created_at', 'status']);

        return response()->json([
            'success' => true,
            'data' => $orders->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'order_date' => optional($o->order_date ?: $o->created_at)->toDateString(),
                'status' => OrderStatus::label($o->status),
            ]),
        ]);
    }

    public function order($id)
    {
        $order = EcommerceOrder::query()->with('items.product')->findOrFail((int) $id);

        return response()->json(['success' => true, 'data' => $this->orderPayload($order)]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'payload' => 'required|string',
            'files' => 'nullable|array|max:20',
            'files.*' => 'file|max:' . self::MAX_KB . '|mimes:' . implode(',', self::FILE_EXT),
        ]);

        $p = json_decode($request->input('payload'), true);
        if (! is_array($p)) {
            throw ValidationException::withMessages(['payload' => 'The form data could not be read.']);
        }

        $type = $p['type'] ?? '';
        if (! in_array($type, SalesDocument::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Unknown document type.']);
        }

        $built = $type === 'credit_memo' ? $this->buildCreditMemo($p) : $this->buildInvoiceOrEstimate($type, $p);

        $attachments = [];
        foreach ((array) $request->file('files', []) as $file) {
            $attachments[] = [
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'path' => $file->store('sales-documents', 'public'),
            ];
        }

        $built['details'] = SalesDocument::withActivity($built['details'] ?? [], 'created', ['invoice' => 'Invoice', 'estimate' => 'Estimate', 'credit_memo' => 'Credit memo'][$type] . ' created', null, $request->user());

        $doc = DB::transaction(function () use ($type, $built, $attachments, $request) {
            return SalesDocument::create($built + [
                'type' => $type,
                'number' => $this->nextNumber($type, true),
                'attachments' => $attachments,
                'created_by' => optional($request->user())->id,
            ]);
        });

        $label = ['invoice' => 'Invoice', 'estimate' => 'Estimate', 'credit_memo' => 'Credit memo'][$type];

        return response()->json([
            'success' => true,
            'message' => "{$label} {$doc->number} created.",
            'data' => array_merge($doc->toArray(), [
                'attachments' => collect($doc->attachments)->map(fn ($a) => $a + ['url' => Storage::disk('public')->url($a['path'])])->all(),
            ]),
        ], 201);
    }

    /**
     * Invoice Builder in edit mode (Invoice List "Edit"). Same checks and totals as create; payment,
     * activity and existing attachments are kept. Paid or cancelled invoices are locked.
     */
    public function update(Request $request, $id)
    {
        $doc = SalesDocument::query()->findOrFail((int) $id);
        if (! in_array($doc->type, ['invoice', 'estimate'], true)) {
            return response()->json(['success' => false, 'message' => 'Only invoices and estimates can be edited.'], 422);
        }
        if ($doc->type === 'estimate' && ($doc->status === 'approved' || ! empty($doc->details['converted_invoice']))) {
            return response()->json(['success' => false, 'message' => 'An approved estimate cannot be edited. Change its status to Pending first.'], 422);
        }
        if ($doc->type === 'invoice' && in_array($doc->status, ['paid', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => "A {$doc->status} invoice cannot be edited." . ($doc->status === 'paid' ? ' Mark it as unpaid first.' : '')], 422);
        }
        $request->validate([
            'payload' => 'required|string',
            'files' => 'nullable|array|max:20',
            'files.*' => 'file|max:' . self::MAX_KB . '|mimes:' . implode(',', self::FILE_EXT),
            'keep_attachments' => 'nullable|array',
            'keep_attachments.*' => 'string',
        ]);
        $p = json_decode($request->input('payload'), true);
        if (! is_array($p)) {
            throw ValidationException::withMessages(['payload' => 'The form data could not be read.']);
        }
        $built = $this->buildInvoiceOrEstimate($doc->type, $p);
        $noun = $doc->type === 'invoice' ? 'Invoice' : 'Estimate';
        unset($built['status']);

        $old = $doc->details ?? [];
        $built['details'] = array_merge($built['details'], array_intersect_key($old, array_flip(['activity', 'source_order_number', 'source_estimate_number', 'status_changed', 'converted_invoice'])));
        $built['details'] = SalesDocument::withActivity($built['details'], 'edited', "{$noun} edited", 'Total ' . number_format((float) $doc->total, 2) . ' → ' . number_format((float) $built['total'], 2) . '.', $request->user());

        $keep = $request->boolean('remove_all_attachments') ? [] : (array) $request->input('keep_attachments', array_column($doc->attachments ?? [], 'path'));
        $attachments = array_values(array_filter($doc->attachments ?? [], fn ($a) => in_array($a['path'], $keep, true)));
        foreach ((array) $request->file('files', []) as $file) {
            $attachments[] = ['name' => $file->getClientOriginalName(), 'size' => $file->getSize(), 'path' => $file->store('sales-documents', 'public')];
        }
        $built['attachments'] = $attachments;
        $doc->update($built);

        return response()->json(['success' => true, 'message' => "{$noun} {$doc->number} updated.", 'data' => ['id' => $doc->id]]);
    }

    /* ------------------------------------------------------------------ builders */

    private function buildInvoiceOrEstimate(string $type, array $p): array
    {
        $errors = [];
        $c = (array) ($p['customer'] ?? []);
        $d = (array) ($p['details'] ?? []);

        // A customer linked from the dropdown already has an account: only the name and email must be on the
        // invoice. Business name falls back to the customer's name. Manually entered customers need everything.
        $linked = ! empty($c['user_id']) && User::query()->whereKey((int) $c['user_id'])->exists();
        if ($linked && trim((string) ($c['business_name'] ?? '')) === '') {
            $c['business_name'] = trim((string) ($c['customer_name'] ?? ''));
        }
        $requiredCustomer = $linked
            ? ['customer_name' => 'Customer name', 'email' => 'Email']
            : ['business_name' => 'Business name', 'customer_name' => 'Customer name', 'address' => 'Address', 'email' => 'Email', 'phone' => 'Phone'];
        foreach ($requiredCustomer as $k => $label) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                $errors["customer.$k"] = "$label is required.";
            }
        }
        if (! empty($c['email']) && ! filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['customer.email'] = 'Enter a valid email address.';
        }

        $dateKeys = $type === 'invoice'
            ? ['invoice_date' => 'Invoice date', 'valid_until' => 'Valid until', 'estimated_completion_date' => 'Estimated completion date']
            : ['estimate_date' => 'Estimate date', 'payment_due_date' => 'Payment due date'];
        foreach ($dateKeys as $k => $label) {
            if (empty($d[$k]) || strtotime((string) $d[$k]) === false) {
                $errors["details.$k"] = "$label is required.";
            }
        }
        $start = $type === 'invoice' ? 'invoice_date' : 'estimate_date';
        $end = $type === 'invoice' ? 'valid_until' : 'payment_due_date';
        if (empty($errors["details.$start"]) && empty($errors["details.$end"]) && strtotime($d[$end]) < strtotime($d[$start])) {
            $errors["details.$end"] = 'Must be on or after the ' . ($type === 'invoice' ? 'invoice' : 'estimate') . ' date.';
        }
        if (! in_array($d['payment_terms'] ?? '', self::PAYMENT_TERMS, true)) {
            $errors['details.payment_terms'] = 'Choose the payment terms.';
        }
        if ($type === 'invoice' && ! in_array($d['fulfillment_method'] ?? '', self::FULFILLMENT_METHODS, true)) {
            $errors['details.fulfillment_method'] = 'Choose the fulfillment method.';
        }

        $items = $this->cleanItems((array) ($p['items'] ?? []), $errors);

        $s = (array) ($p['summary'] ?? []);
        $shipping = max(0, round((float) ($s['shipping'] ?? 0), 2));
        $extras = [];
        foreach ((array) ($s['extra_charges'] ?? []) as $i => $ch) {
            $name = trim((string) ($ch['name'] ?? ''));
            $amount = round((float) ($ch['amount'] ?? 0), 2);
            if ($name === '' || $amount <= 0) {
                $errors["summary.extra_charges.$i"] = 'Each extra charge needs a name and an amount above 0.';
                continue;
            }
            $extras[] = ['name' => mb_substr($name, 0, 120), 'amount' => $amount];
        }
        $discountType = ($s['discount_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
        $discountValue = max(0, (float) ($s['discount_value'] ?? 0));
        if ($discountType === 'percentage' && $discountValue > 100) {
            $errors['summary.discount_value'] = 'A percentage discount cannot be more than 100%.';
        }
        $taxMode = (string) ($s['tax_type'] ?? 'items');
        if ($taxMode !== 'items' && ! $this->taxRate($taxMode, true)) {
            $errors['summary.tax_type'] = 'Choose a tax type.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $totals = $this->computeTotals($items, $shipping, $extras, $discountType, $discountValue, $taxMode);

        $details = array_intersect_key($d, array_flip(['invoice_date', 'valid_until', 'estimate_date', 'payment_due_date', 'payment_terms', 'po_number', 'sales_rep_id', 'sales_rep_name', 'fulfillment_method', 'estimated_completion_date', 'scope_of_work']));

        return [
            'status' => $type === 'invoice' ? 'unpaid' : 'pending',
            'user_id' => ! empty($c['user_id']) ? (int) $c['user_id'] : null,
            'customer' => array_intersect_key($c, array_flip(['user_id', 'business_name', 'customer_name', 'account_number', 'address', 'email', 'phone', 'fax'])),
            'details' => $details,
            'items' => $items,
            'charges' => ['shipping' => $shipping, 'extra_charges' => $extras, 'discount_type' => $discountType, 'discount_value' => $discountValue, 'tax_type' => $taxMode],
            'totals' => $totals,
            'message' => mb_substr((string) ($p['message'] ?? ''), 0, 5000),
            'terms' => $this->cleanHtml(mb_substr((string) ($p['terms'] ?? ''), 0, 20000)),
            'total' => $totals['total'],
        ];
    }

    private function buildCreditMemo(array $p): array
    {
        $errors = [];
        $c = (array) ($p['customer'] ?? []);
        $d = (array) ($p['details'] ?? []);

        $user = ! empty($c['user_id']) ? User::find((int) $c['user_id']) : null;
        if (! $user) {
            $errors['customer.user_id'] = 'Select a customer.';
        }
        $order = ! empty($d['order_id']) ? EcommerceOrder::find((int) $d['order_id']) : null;
        if (! $order) {
            $errors['details.order_id'] = 'Select the related order.';
        } elseif ($user && (int) $order->user_id !== (int) $user->id) {
            $errors['details.order_id'] = 'This order does not belong to the selected customer.';
        }
        if (trim((string) ($d['invoice_number'] ?? '')) === '') {
            $errors['details.invoice_number'] = 'Enter the invoice number.';
        }
        foreach (['credit_date' => 'Credit date', 'expiration_date' => 'Credit expiration date'] as $k => $label) {
            if (empty($d[$k]) || strtotime((string) $d[$k]) === false) {
                $errors["details.$k"] = "$label is required.";
            }
        }
        if (empty($errors['details.credit_date']) && empty($errors['details.expiration_date']) && strtotime($d['expiration_date']) < strtotime($d['credit_date'])) {
            $errors['details.expiration_date'] = 'Must be on or after the credit date.';
        }
        if (! in_array($d['reason'] ?? '', self::CREDIT_REASONS, true)) {
            $errors['details.reason'] = 'Choose a credit reason.';
        }
        if (trim((string) ($d['description'] ?? '')) === '') {
            $errors['details.description'] = 'Describe why this credit is issued.';
        }

        $items = $this->cleanItems((array) ($p['items'] ?? []), $errors);

        $s = (array) ($p['summary'] ?? []);
        $includeShipping = ! empty($s['include_shipping']);
        $includeOther = ! empty($s['include_other']);
        $shipping = $includeShipping && $order ? round((float) $order->shipping_amount, 2) : 0.0;
        $other = $includeOther ? max(0, round((float) ($s['other_amount'] ?? 0), 2)) : 0.0;

        $itemSubtotal = round(array_sum(array_column($items, 'line_total')), 2);
        $tax = round(array_sum(array_map(fn ($i) => $i['line_total'] * $this->taxRate($i['tax_type']) / 100, $items)), 2);
        $eligible = round($itemSubtotal + $tax + $shipping + $other, 2);
        $amount = round((float) ($d['credit_amount'] ?? 0), 2);
        if ($amount <= 0) {
            $errors['details.credit_amount'] = 'Credit amount must be above 0.';
        } elseif ($amount > $eligible) {
            $errors['details.credit_amount'] = 'Credit amount cannot be more than the total eligible credit ($' . number_format($eligible, 2) . ').';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'status' => 'issued',
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => $this->customerPayload($user),
            'details' => [
                'order_number' => $order->order_number,
                'order_date' => optional($order->order_date ?: $order->created_at)->toDateString(),
                'order_status' => OrderStatus::label($order->status),
                'invoice_number' => trim((string) $d['invoice_number']),
                'credit_date' => $d['credit_date'],
                'expiration_date' => $d['expiration_date'],
                'reason' => $d['reason'],
                'description' => mb_substr((string) $d['description'], 0, 5000),
            ],
            'items' => $items,
            'charges' => ['include_shipping' => $includeShipping, 'shipping' => $shipping, 'include_other' => $includeOther, 'other' => $other],
            'totals' => ['item_subtotal' => $itemSubtotal, 'tax' => $tax, 'eligible' => $eligible, 'total' => $amount],
            'total' => $amount,
        ];
    }

    /* ------------------------------------------------------------------ helpers */

    private function cleanItems(array $rows, array &$errors): array
    {
        $items = [];
        foreach ($rows as $i => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $qty = (float) ($row['qty'] ?? 0);
            $price = round((float) ($row['unit_price'] ?? 0), 2);
            $tax = (string) ($row['tax_type'] ?? '');
            if ($name === '') {
                $errors["items.$i.name"] = 'Choose a product or service.';
            }
            if ($qty <= 0) {
                $errors["items.$i.qty"] = 'Quantity must be above 0.';
            }
            if ($price < 0) {
                $errors["items.$i.unit_price"] = 'Unit price cannot be negative.';
            }
            if (! $this->taxRate($tax, true)) {
                $errors["items.$i.tax_type"] = 'Choose a tax type.';
            }
            $items[] = [
                'product_id' => ! empty($row['product_id']) ? (int) $row['product_id'] : null,
                'name' => mb_substr($name, 0, 200),
                'description' => mb_substr((string) ($row['description'] ?? ''), 0, 2000),
                'image' => is_string($row['image'] ?? null) ? mb_substr($row['image'], 0, 1000) : null,
                'qty' => $qty,
                'unit_price' => $price,
                'tax_type' => $tax,
                'line_total' => round($qty * $price, 2),
            ];
        }
        if (! $items) {
            $errors['items'] = 'Add at least one item.';
        }

        return $items;
    }

    public function computeTotals(array $items, float $shipping, array $extras, string $discountType, float $discountValue, string $taxMode): array
    {
        $subtotal = round(array_sum(array_column($items, 'line_total')), 2);
        $discount = $discountType === 'percentage' ? round($subtotal * min($discountValue, 100) / 100, 2) : round(min($discountValue, $subtotal), 2);
        $taxable = $subtotal - $discount;
        if ($taxMode === 'items') {
            $ratio = $subtotal > 0 ? $taxable / $subtotal : 0;
            $tax = round(array_sum(array_map(fn ($i) => $i['line_total'] * $ratio * $this->taxRate($i['tax_type']) / 100, $items)), 2);
        } else {
            $tax = round($taxable * $this->taxRate($taxMode) / 100, 2);
        }
        $extraTotal = round(array_sum(array_column($extras, 'amount')), 2);

        return [
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'extra_charges' => $extraTotal,
            'discount' => $discount,
            'tax' => $tax,
            'total' => round($taxable + $shipping + $extraTotal + $tax, 2),
        ];
    }

    /** Terms come from a small rich-text editor: keep its formatting tags, drop scripts, handlers and javascript: links. */
    private function cleanHtml(string $html): string
    {
        $html = strip_tags($html, '<p><br><b><strong><i><em><u><span><div><ol><ul><li><h3><h4><a><font>');
        $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace('/(href|src)\s*=\s*("|\')?\s*javascript:[^"\'>\s]*("|\')?/i', '', $html);

        return (string) $html;
    }

    /** Rate in percent; with $exists returns whether the tax type is known (true even for 0%). */
    private function taxRate(string $type, bool $exists = false)
    {
        foreach (self::TAX_TYPES as $t) {
            if ($t['value'] === $type) {
                return $exists ? true : (float) $t['rate'];
            }
        }

        return $exists ? false : 0.0;
    }

    public function nextNumber(string $type, bool $lock = false): string
    {
        $prefix = SalesDocument::PREFIX[$type];
        $query = SalesDocument::query()->where('type', $type);
        if ($lock) {
            $query->lockForUpdate();
        }
        $max = 0;
        foreach ($query->pluck('number') as $number) {
            if (preg_match('/(\d+)$/', (string) $number, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $prefix . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    public function customerPayload(User $u): array
    {
        $address = $u->address;
        if (is_string($address) && str_starts_with(trim($address), '{')) {
            $decoded = json_decode($address, true);
            if (is_array($decoded)) {
                $address = implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $decoded)));
            }
        }

        if (! is_string($address) || trim($address) === '') {
            $saved = $u->addresses()->orderByDesc('is_default')->latest('id')->first();
            $address = $saved ? implode(', ', array_filter(array_map(fn ($v) => trim((string) $v), [
                $saved->address_line_1 ?: $saved->address, $saved->address_line_2, $saved->city, $saved->state, $saved->zip_code ?: $saved->postal_code, $saved->country,
            ]))) : '';
        }

        return [
            'user_id' => $u->id,
            'type' => $u->role === 'business' ? 'business' : 'customer',
            'business_name' => (string) ($u->business_name ?? ''),
            'customer_name' => (string) $u->name,
            'account_number' => (string) ($u->customer_account_number ?? ''),
            'address' => is_string($address) ? $address : '',
            'email' => (string) $u->email,
            'phone' => (string) ($u->phone ?? ''),
            'fax' => (string) ($u->fax_number ?? ''),
            'payment_terms' => (string) ($u->payment_terms ?? ''),
        ];
    }

    private function orderPayload(EcommerceOrder $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_date' => optional($order->order_date ?: $order->created_at)->toDateString(),
            'status' => OrderStatus::label($order->status),
            'shipping_amount' => (float) $order->shipping_amount,
            'items' => $order->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'name' => $i->product_name,
                'description' => trim(strip_tags((string) ($i->product?->short_description ?? ''))),
                'image' => $i->product?->image_url,
                'qty' => (int) $i->quantity,
                'unit_price' => (float) $i->unit_price,
            ])->values(),
        ];
    }
}
