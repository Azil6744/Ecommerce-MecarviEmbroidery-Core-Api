<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceOrderProof;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\User;
use App\Services\AdminCustomerDirectoryService;
use App\Services\AdminFormOptions;
use App\Services\CreditMemoEligibilityService;
use App\Support\CentralAccountNumber;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin Sales & CRM builders (admin panel only, not shown in the user/business panels):
 * Invoice Builder, Estimate Builder and Issue Credit Memo.
 * Totals are always recomputed here from the items; the client values are only a preview.
 */
class SalesDocumentController extends Controller
{
    /** Tax types already on the document being edited; they stay valid after their rate was changed or removed. */
    private array $docTaxes = [];

    private ?array $taxTypes = null;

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
        if (empty($data['customer']['type'])) {
            // Saved before the builder asked "Customer or Business".
            $linked = $doc->user_id ? User::query()->find($doc->user_id) : null;
            $business = trim((string) ($data['customer']['business_name'] ?? ''));
            $data['customer']['type'] = $linked
                ? $this->accountType($linked)
                : ($business !== '' && $business !== trim((string) ($data['customer']['customer_name'] ?? '')) ? 'business' : 'customer');
        }
        $data['tax_types'] = $this->uniqueTaxes([...$this->documentTaxes($doc), ...AdminFormOptions::taxTypes(), ...AdminFormOptions::LEGACY_TAXES]);
        $data['payment_methods'] = AdminFormOptions::names('payment_methods');
        if ($doc->type === 'credit_memo' && $doc->order) {
            // Live order status; the stored one is what it was when the memo was issued.
            $data['details']['order_status'] = OrderStatus::label($doc->order->status);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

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
            'payment_method' => ['required_if:status,paid', 'nullable', Rule::in(AdminFormOptions::names('payment_methods'))],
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
                'tax_types' => AdminFormOptions::taxTypes(),
                'payment_terms' => AdminFormOptions::names('payment_terms'),
                'fulfillment_methods' => AdminFormOptions::names('fulfillment_methods'),
                'credit_reasons' => AdminFormOptions::names('credit_reasons'),
                'payment_methods' => AdminFormOptions::names('payment_methods'),
                'templates' => AdminFormOptions::templates($type),
                'sales_reps' => $reps,
                'max_file_kb' => self::MAX_KB,
                'file_types' => self::FILE_EXT,
            ],
        ]);
    }

    /** Payment terms (Variables) and taxes (Tax Configuration) for the other admin forms. */
    public function formOptions()
    {
        return response()->json(['success' => true, 'data' => [
            'payment_terms' => AdminFormOptions::names('payment_terms'),
            'tax_types' => AdminFormOptions::taxTypes(),
        ]]);
    }

    /** `type=customer|business` limits the search to that kind of account (same split as the Customer / Business Management pages). */
    public function customers(Request $request)
    {
        $type = $request->query('type');
        $search = trim((string) $request->query('search', ''));
        if ($request->boolean('invoiced')) {
            return response()->json(['success' => true, 'data' => $this->invoicedCustomers($type === 'business' ? 'business' : 'customer', $search)]);
        }
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';

        $base = in_array($type, ['customer', 'business'], true)
            ? app(AdminCustomerDirectoryService::class)->audienceQuery($type)
            : User::query()->whereIn('role', ['customer', 'business']);

        $users = $base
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

    /**
     * Everyone we created an invoice for (Issue Credit Memo), including customers typed in by hand who have
     * no account. Contact details are the ones on their latest invoice.
     */
    private function invoicedCustomers(string $type, string $search): array
    {
        $invoices = SalesDocument::query()->where('type', 'invoice')->orderByDesc('id')->get(['id', 'user_id', 'customer']);
        $emails = $invoices->map(fn (SalesDocument $d) => $this->invoiceEmail($d))->filter()->unique()->values();
        $users = User::query()->whereIn('id', $invoices->pluck('user_id')->filter()->unique())->orWhereIn(DB::raw('LOWER(email)'), $emails)->get();
        $byId = $users->keyBy('id');
        $byEmail = $users->keyBy(fn (User $u) => strtolower(trim((string) $u->email)));

        $rows = [];
        foreach ($invoices as $doc) {
            $email = $this->invoiceEmail($doc);
            $user = $byId->get($doc->user_id) ?? ($email !== '' ? $byEmail->get($email) : null);
            if (! $user && $email === '') {
                continue;
            }
            $key = $user ? "u{$user->id}" : $email;
            if (isset($rows[$key])) {
                $rows[$key]['invoice_count']++;

                continue;
            }
            $c = $doc->customer ?? [];
            $text = fn (string $k) => trim((string) ($c[$k] ?? ''));
            $rows[$key] = [
                'user_id' => $user?->id,
                'type' => $user ? $this->accountType($user) : $this->invoiceAccountType($c),
                'business_name' => $text('business_name') === $text('customer_name') ? '' : $text('business_name'),
                'customer_name' => $text('customer_name') ?: (string) $user?->name,
                'account_number' => $text('account_number'),
                'address' => $text('address'),
                'email' => $user ? (string) $user->email : $text('email'),
                'phone' => $text('phone'),
                'fax' => $text('fax'),
                'invoice_count' => 1,
            ];
        }

        $needle = mb_strtolower($search);

        return collect($rows)
            ->filter(fn ($r) => $r['type'] === $type)
            ->filter(fn ($r) => $needle === '' || str_contains(mb_strtolower(implode(' ', [$r['customer_name'], $r['business_name'], $r['email'], $r['account_number'], $r['phone']])), $needle))
            ->sortBy(fn ($r) => mb_strtolower($r['business_name'] ?: $r['customer_name']))
            ->values()->all();
    }

    private function invoiceEmail(SalesDocument $doc): string
    {
        return strtolower(trim((string) ($doc->customer['email'] ?? '')));
    }

    /** Kind of a typed-in customer; older invoices did not save it. */
    private function invoiceAccountType(array $c): string
    {
        if (in_array($c['type'] ?? null, ['customer', 'business'], true)) {
            return $c['type'];
        }
        $business = trim((string) ($c['business_name'] ?? ''));

        return $business !== '' && $business !== trim((string) ($c['customer_name'] ?? '')) ? 'business' : 'customer';
    }

    /** Is this invoice made out to this account, or (no account) to this email address? */
    private function invoiceBelongsTo(SalesDocument $doc, ?User $user, string $email): bool
    {
        if ($user && (int) $doc->user_id === (int) $user->id) {
            return true;
        }
        $email = strtolower(trim($user ? (string) $user->email : $email));

        return $email !== '' && $this->invoiceEmail($doc) === $email
            && (! $doc->user_id || ! User::query()->whereKey($doc->user_id)->exists());
    }

    /**
     * All invoices of a customer for the credit memo "Invoice Number" select (`user_id`, or `email` when the
     * customer has no account). Only paid ones can be credited; the others are listed with their status.
     */
    public function customerInvoices(Request $request)
    {
        $user = $request->filled('user_id') ? User::query()->find((int) $request->query('user_id')) : null;
        $email = (string) $request->query('email', '');

        $invoices = SalesDocument::query()->where('type', 'invoice')->orderByDesc('id')->get()
            ->filter(fn (SalesDocument $d) => $this->invoiceBelongsTo($d, $user, $email))->values();

        return response()->json([
            'success' => true,
            'data' => $invoices->map(fn (SalesDocument $d) => [
                'id' => $d->id,
                'number' => $d->number,
                'date' => $d->details['invoice_date'] ?? optional($d->created_at)->toDateString(),
                'status' => ucfirst((string) $d->status),
                'creditable' => CreditMemoEligibilityService::isCompleted($d),
                'total' => round((float) $d->total, 2),
                'products' => collect($d->items ?? [])->pluck('name')->filter()->values(),
                'image' => collect($d->items ?? [])->pluck('image')->filter()->first(),
            ]),
        ]);
    }

    /** One completed invoice and what can still be credited on it. */
    public function invoice($id)
    {
        $doc = SalesDocument::query()->where('type', 'invoice')->findOrFail((int) $id);
        if (! CreditMemoEligibilityService::isCompleted($doc)) {
            return response()->json(['success' => false, 'message' => 'Only completed (paid) invoices can be credited.'], 422);
        }

        return response()->json(['success' => true, 'data' => $this->invoicePayload($doc)]);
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

        $built = $type === 'credit_memo' ? [] : $this->buildInvoiceOrEstimate($type, $p);

        $attachments = [];
        foreach ((array) $request->file('files', []) as $file) {
            $attachments[] = [
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'path' => $file->store('sales-documents', 'public'),
            ];
        }

        $doc = DB::transaction(function () use ($type, $p, $built, $attachments, $request) {
            if ($type === 'credit_memo') {
                $built = $this->buildCreditMemo($p); // locks the invoice, so two memos cannot use the same credit
            }
            $built['details'] = SalesDocument::withActivity($built['details'] ?? [], 'created', ['invoice' => 'Invoice', 'estimate' => 'Estimate', 'credit_memo' => 'Credit memo'][$type] . ' created', null, $request->user());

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
        $this->docTaxes = [...$this->documentTaxes($doc), ...AdminFormOptions::LEGACY_TAXES];
        $built = $this->buildInvoiceOrEstimate($doc->type, $p, $doc->details ?? []);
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

    private function buildInvoiceOrEstimate(string $type, array $p, array $saved = []): array
    {
        $errors = [];
        $c = (array) ($p['customer'] ?? []);
        $d = (array) ($p['details'] ?? []);

        if (! in_array($c['type'] ?? null, ['customer', 'business'], true)) {
            $errors['customer.type'] = 'Select Customer or Business.';
        }

        // A customer linked from the dropdown already has an account: only the name and email must be on the
        // invoice. Business name falls back to the customer's name. Manually entered accounts need
        // everything, except that a Customer (not a Business) may have no business name.
        $linked = ! empty($c['user_id']) && User::query()->whereKey((int) $c['user_id'])->exists();
        if (($linked || ($c['type'] ?? null) === 'customer') && trim((string) ($c['business_name'] ?? '')) === '') {
            $c['business_name'] = trim((string) ($c['customer_name'] ?? ''));
        }
        $requiredCustomer = $linked
            ? ['customer_name' => 'Customer name', 'email' => 'Email']
            : ['business_name' => 'Business name', 'customer_name' => 'Customer name', 'address' => 'Address', 'email' => 'Email', 'phone' => 'Phone'];
        if (($c['type'] ?? null) === 'customer') {
            unset($requiredCustomer['business_name']);
        }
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
            : ['estimate_date' => 'Estimate date', 'payment_due_date' => 'Payment due date', 'estimated_completion_date' => 'Estimated completion date'];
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
        if (! in_array($d['payment_terms'] ?? '', AdminFormOptions::names('payment_terms', $saved['payment_terms'] ?? null), true)) {
            $errors['details.payment_terms'] = 'Choose the payment terms.';
        }
        if (! in_array($d['fulfillment_method'] ?? '', AdminFormOptions::names('fulfillment_methods', $saved['fulfillment_method'] ?? null), true)) {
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
            'customer' => array_intersect_key($c, array_flip(['user_id', 'type', 'business_name', 'customer_name', 'account_number', 'address', 'email', 'phone', 'fax'])),
            'details' => $details,
            'items' => $items,
            'charges' => ['shipping' => $shipping, 'extra_charges' => $extras, 'discount_type' => $discountType, 'discount_value' => $discountValue, 'tax_type' => $taxMode] + ($taxMode === 'items' ? [] : $this->taxSnapshot($taxMode)),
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
        $email = trim((string) ($c['email'] ?? ''));
        if (! $user && $email === '') {
            $errors['customer.user_id'] = 'Select a customer.';
        }
        // Locked, so two memos cannot use the same credit.
        $invoice = ! empty($d['invoice_id']) ? SalesDocument::query()->where('type', 'invoice')->lockForUpdate()->find((int) $d['invoice_id']) : null;
        if (! $invoice) {
            $errors['details.invoice_id'] = 'Select the invoice.';
        } elseif (empty($errors['customer.user_id']) && ! $this->invoiceBelongsTo($invoice, $user, $email)) {
            $errors['details.invoice_id'] = 'This invoice does not belong to the selected customer.';
        } elseif (! CreditMemoEligibilityService::isCompleted($invoice)) {
            $errors['details.invoice_id'] = 'Only completed (paid) invoices can be credited.';
        }
        $credit = $invoice && empty($errors['details.invoice_id']) ? app(CreditMemoEligibilityService::class)->forInvoice($invoice) : null;
        foreach (['credit_date' => 'Credit date', 'expiration_date' => 'Credit expiration date'] as $k => $label) {
            if (empty($d[$k]) || strtotime((string) $d[$k]) === false) {
                $errors["details.$k"] = "$label is required.";
            }
        }
        if (empty($errors['details.credit_date']) && empty($errors['details.expiration_date']) && strtotime($d['expiration_date']) < strtotime($d['credit_date'])) {
            $errors['details.expiration_date'] = 'Must be on or after the credit date.';
        }
        if (! in_array($d['reason'] ?? '', AdminFormOptions::names('credit_reasons'), true)) {
            $errors['details.reason'] = 'Choose a credit reason.';
        }
        if (trim((string) ($d['description'] ?? '')) === '') {
            $errors['details.description'] = 'Describe why this credit is issued.';
        }

        // Credited items are optional: a plain amount can be credited on the invoice.
        $items = $credit ? $this->cleanCreditItems((array) ($p['items'] ?? []), $credit, $errors) : [];

        $s = (array) ($p['summary'] ?? []);
        $includeShipping = ! empty($s['include_shipping']);
        $includeOther = ! empty($s['include_other']);
        $shipping = $includeShipping && $credit ? $credit['shipping'] : 0.0;
        $other = $includeOther ? max(0, round((float) ($s['other_amount'] ?? 0), 2)) : 0.0;
        if ($credit && $other > $credit['other_charges']) {
            $errors['summary.other_amount'] = 'Other charges left to credit on this invoice: $' . number_format($credit['other_charges'], 2) . '.';
        }

        // The customer paid the item prices less the invoice discount, so that is what the items are worth.
        $itemSubtotal = round(array_sum(array_column($items, 'line_total')), 2);
        $discountRate = $credit['discount_rate'] ?? 0;
        $discount = round($itemSubtotal * $discountRate, 2);
        $tax = round(array_sum(array_map(fn ($i) => $i['line_total'] * (1 - $discountRate) * ($i['tax_rate'] ?? 0) / 100, $items)), 2);
        $limit = (float) ($credit['remaining'] ?? 0);
        $requested = round($itemSubtotal - $discount + $tax + $shipping + $other, 2);
        // Items / charges picked: their value (never above what is left). Nothing picked: what is left on the invoice.
        $eligible = round($requested > 0 ? min($requested, $limit) : $limit, 2);
        $amount = round((float) ($d['credit_amount'] ?? 0), 2);
        if ($credit && $limit <= 0) {
            $errors['details.credit_amount'] = 'Nothing is left to credit on this invoice.';
        } elseif ($amount <= 0) {
            $errors['details.credit_amount'] = 'Credit amount must be above 0.';
        } elseif ($credit && $amount > $limit) {
            $errors['details.credit_amount'] = 'Credit amount cannot be more than what is left on the invoice ($' . number_format($limit, 2) . ').';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $id = $invoice->details;

        return [
            'status' => 'issued',
            'user_id' => $user?->id,
            'order_id' => null,
            // No account: the customer as typed on the invoice.
            'customer' => $user ? $this->customerPayload($user) : ['type' => $this->invoiceAccountType($invoice->customer ?? [])] + ($invoice->customer ?? []),
            'details' => [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->number,
                'invoice_total' => round((float) $invoice->total, 2),
                'invoice_date' => $id['invoice_date'] ?? null,
                'invoice_status' => 'Paid',
                'order_number' => $id['source_order_number'] ?? null,
                'credit_date' => $d['credit_date'],
                'expiration_date' => $d['expiration_date'],
                'reason' => $d['reason'],
                'description' => mb_substr((string) $d['description'], 0, 5000),
            ],
            'items' => $items,
            'charges' => ['include_shipping' => $includeShipping, 'shipping' => $shipping, 'include_other' => $includeOther, 'other' => $other],
            'totals' => ['item_subtotal' => $itemSubtotal, 'discount' => $discount, 'tax' => $tax, 'eligible' => max($eligible, $amount), 'total' => $amount],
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
            ] + $this->taxSnapshot($tax) + [
                'line_total' => round($qty * $price, 2),
            ];
        }
        if (! $items) {
            $errors['items'] = 'Add at least one item.';
        }

        return $items;
    }

    /** Credited items must be lines of the invoice: name, product and image come from it, quantity and price cannot go above it. */
    private function cleanCreditItems(array $rows, array $credit, array &$errors): array
    {
        $lines = collect($credit['items'])->keyBy('id');
        $taxes = collect($credit['tax_types'])->keyBy('value');
        $seen = [];
        $items = [];
        foreach (array_values($rows) as $i => $row) {
            $source = $lines->get((int) ($row['invoice_line'] ?? 0));
            if (! $source) {
                $errors["items.$i.name"] = 'Choose a product from the invoice.';
                continue;
            }
            $qty = (float) ($row['qty'] ?? 0);
            $price = round((float) ($row['unit_price'] ?? 0), 2);
            $line = round($qty * $price, 2);
            if (isset($seen[$source['id']])) {
                $errors["items.$i.name"] = 'This product is already in the list.';
            } elseif ($source['remaining_amount'] <= 0) {
                $errors["items.$i.name"] = 'This product has nothing left to credit.';
            } elseif ($qty <= 0 || floor($qty) !== $qty) {
                $errors["items.$i.qty"] = 'Quantity must be a whole number above 0.';
            } elseif ($qty > $source['remaining_qty']) {
                $errors["items.$i.qty"] = "Only {$source['remaining_qty']} can be credited.";
            } elseif ($price <= 0) {
                $errors["items.$i.unit_price"] = 'Unit price must be above 0.';
            } elseif ($price > $source['unit_price']) {
                $errors["items.$i.unit_price"] = 'Unit price cannot be more than the invoice price ($' . number_format($source['unit_price'], 2) . ').';
            } elseif ($line > $source['remaining_amount']) {
                $errors["items.$i.unit_price"] = 'Only $' . number_format($source['remaining_amount'], 2) . ' is left to credit on this product.';
            }
            $seen[$source['id']] = true;
            $tax = $taxes->get((string) ($row['tax_type'] ?? ''));
            if (! $tax) {
                $errors["items.$i.tax_type"] = 'Choose a tax type.';
            }
            $items[] = [
                'invoice_line' => $source['id'],
                'product_id' => $source['product_id'],
                'name' => mb_substr($source['name'], 0, 200),
                'description' => mb_substr((string) ($row['description'] ?? ''), 0, 2000),
                'image' => $source['image'],
                'qty' => $qty,
                'unit_price' => $price,
                'tax_type' => $tax['value'] ?? null,
                'line_total' => $line,
            ] + ($tax ? ['tax_label' => $tax['label'], 'tax_short' => $tax['short'], 'tax_rate' => (float) $tax['rate']] : []);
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
        $tax = $this->findTax($type);

        return $exists ? $tax !== null : (float) ($tax['rate'] ?? 0);
    }

    private function findTax(string $type): ?array
    {
        $this->taxTypes ??= AdminFormOptions::taxTypes();

        return collect([...$this->taxTypes, ...$this->docTaxes])->firstWhere('value', $type);
    }

    /** Name and rate are saved with the document, so later changes in Tax Configuration don't rewrite it. */
    private function taxSnapshot(string $type): array
    {
        $tax = $this->findTax($type);

        return $tax ? ['tax_label' => $tax['label'], 'tax_short' => $tax['short'], 'tax_rate' => (float) $tax['rate']] : [];
    }

    /** Tax types as they were saved on a document. */
    private function documentTaxes(SalesDocument $doc): array
    {
        return $this->uniqueTaxes(collect([...($doc->items ?? []), $doc->charges ?? []])
            ->filter(fn ($r) => ! empty($r['tax_type']) && isset($r['tax_label']))
            ->map(fn ($r) => ['value' => $r['tax_type'], 'label' => $r['tax_label'], 'short' => $r['tax_short'] ?? $r['tax_label'], 'rate' => (float) ($r['tax_rate'] ?? 0)])
            ->values()->all());
    }

    private function uniqueTaxes(array $taxes): array
    {
        return collect($taxes)->unique('value')->values()->all();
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

        $isBusiness = $this->accountType($u) === 'business';

        return [
            'user_id' => $u->id,
            'type' => $isBusiness ? 'business' : 'personal',
            'business_name' => (string) ($u->business_name ?? ''),
            'customer_name' => (string) $u->name,
            'account_number' => (string) (CentralAccountNumber::resolve(null, $u, $isBusiness) ?? ''),
            'address' => is_string($address) ? $address : '',
            'email' => (string) $u->email,
            'phone' => $this->contactNumber($u, 'phone'),
            'fax' => $this->contactNumber($u, 'fax'),
            'payment_terms' => (string) ($u->payment_terms ?? ''),
        ];
    }

    private function accountType(User $u): string
    {
        return in_array($u->role, AdminCustomerDirectoryService::BUSINESS_ROLES, true)
            || trim((string) $u->business_name) !== ''
            || $u->hasRole(AdminCustomerDirectoryService::BUSINESS_ROLES) ? 'business' : 'customer';
    }

    /**
     * Phone / fax of an account. Many accounts have none on the users row, so fall back to the other places
     * the customer gave it: central login account, address book, earlier invoices/estimates, orders, quotes.
     */
    private function contactNumber(User $u, string $kind): string
    {
        $sources = $kind === 'fax'
            ? [fn () => $u->fax_number, fn () => $this->lastDocumentValue($u, 'fax')]
            : [
                fn () => $u->phone,
                fn () => $this->centralPhone((string) $u->email),
                fn () => $u->addresses()->whereNotNull('phone')->where('phone', '!=', '')->orderByDesc('is_default')->latest('id')->value('phone'),
                fn () => $this->lastDocumentValue($u, 'phone'),
                fn () => $u->orders()->whereNotNull('customer_phone')->where('customer_phone', '!=', '')->latest('id')->value('customer_phone'),
                fn () => $u->quotations()->whereNotNull('customer_phone')->where('customer_phone', '!=', '')->latest('id')->value('customer_phone'),
            ];
        foreach ($sources as $source) {
            $value = trim((string) $source());
            if (preg_match('/\d/', $value)) { // skips blanks and placeholders such as "N/A"
                return $value;
            }
        }

        return '';
    }

    private function lastDocumentValue(User $u, string $key): string
    {
        return (string) SalesDocument::query()->where('user_id', $u->id)->latest('id')->limit(20)->get(['id', 'customer'])
            ->map(fn (SalesDocument $d) => trim((string) ($d->customer[$key] ?? '')))
            ->first(fn ($v) => $v !== '');
    }

    private bool $centralDown = false;

    private function centralPhone(string $email): string
    {
        if ($this->centralDown || $email === '') {
            return '';
        }
        try {
            return (string) DB::connection('central_auth')->table('users')
                ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
                ->value('phone');
        } catch (\Throwable) {
            $this->centralDown = true; // one failed try per request is enough

            return '';
        }
    }

    private function invoicePayload(SalesDocument $doc): array
    {
        $d = $doc->details ?? [];

        return [
            'id' => $doc->id,
            'number' => $doc->number,
            'date' => $d['invoice_date'] ?? optional($doc->created_at)->toDateString(),
            'status' => 'Paid',
            'related_order' => $d['source_order_number'] ?? null,
            'credit' => app(CreditMemoEligibilityService::class)->forInvoice($doc),
        ];
    }

    /** Product picture of an order line: the one saved with the order, else the product's first image. */
    public static function itemImage(EcommerceOrderItem $item): ?string
    {
        $opts = is_array($item->product_options) ? $item->product_options : [];
        foreach ([$opts['image_url'] ?? null, $opts['product_image'] ?? null, $opts['image'] ?? null, ...array_values((array) ($item->product?->images ?? []))] as $image) {
            $image = is_array($image) ? ($image['url'] ?? $image['path'] ?? null) : $image;
            if (is_string($image) && trim($image) !== '') {
                return EcommerceOrderProof::normalizeStorageUrl($image);
            }
        }

        return null;
    }
}
