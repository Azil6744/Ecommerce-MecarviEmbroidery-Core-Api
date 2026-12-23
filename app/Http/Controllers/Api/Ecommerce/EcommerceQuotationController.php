<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Exceptions\OrderRuleException;
use App\Models\EcommerceQuotation;
use App\Services\QuotationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EcommerceQuotationController extends Controller
{
    public function index(Request $request)
    {
        $quotations = $this->visibleQuery($request)
            ->orderByDesc('created_at')
            ->get()
            ->each(fn (EcommerceQuotation $item) => $this->withoutInternalNotes($request, $item));

        return response()->json(['success' => true, 'data' => $quotations]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'quote_number' => ['nullable', 'string', 'max:255'],
            'product_id' => ['nullable', 'integer'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'customization' => ['nullable', 'array'],
            'metadata' => ['nullable', 'array'],
            'status' => ['nullable', 'string', 'max:80'],
            'total_estimated' => ['nullable', 'numeric', 'min:0'],
            'valid_until' => ['nullable', 'date'],
        ]);

        if (empty($data['contact_email']) && ! empty($data['customer_email'])) {
            $data['contact_email'] = $data['customer_email'];
        }
        if (empty($data['customer_email']) && ! empty($data['contact_email'])) {
            $data['customer_email'] = $data['contact_email'];
        }
        if (empty($data['contact_email'])) {
            $data['contact_email'] = $data['customer_email'] = $request->user()?->email
                ?? throw \Illuminate\Validation\ValidationException::withMessages(['customer_email' => ['Please enter your email address.']]);
        }
        if (! $this->isAdminRequest($request)) {
            // A new request is always open; its number, price and expiry are ours to set.
            unset($data['quote_number'], $data['valid_until']);
            $data['status'] = 'pending';
            if (isset($data['metadata'])) {
                $data['metadata'] = QuotationService::customerMetadata($data['metadata']);
            }
            if (isset($data['customization'])) {
                $data['customization']['attachments'] = $this->uploadedArtwork($data['customization']['attachments'] ?? []);
                unset($data['customization']['artwork_url'], $data['customization']['logo_url']);
            }
        }
        if (! empty($data['product_id']) && ! \App\Models\Product::whereKey($data['product_id'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => ['This product is no longer available.']]);
        }

        if (empty($data['quantity'])) {
            $data['quantity'] = 1;
        }

        if (empty($data['valid_until'])) {
            $data['valid_until'] = now()->addDays(14)->toDateString();
        }

        if (empty($data['quote_number'])) {
            $data['quote_number'] = $this->generateQuoteNumber();
        }

        if (! array_key_exists('status', $data) || blank($data['status'])) {
            $data['status'] = 'pending';
        }

        if (! array_key_exists('total_estimated', $data) || is_null($data['total_estimated'])) {
            $data['total_estimated'] = 0;
        }

        $user = $request->user();
        $userId = $user?->id;
        $customerEmail = strtolower(trim((string) ($data['customer_email'] ?? $data['contact_email'] ?? '')));
        if (! $userId && $customerEmail !== '') {
            $existingUser = \App\Models\User::whereRaw('LOWER(email) = ?', [$customerEmail])->first();
            if ($existingUser) {
                $userId = $existingUser->id;
            }
        }

        if (Schema::hasColumn((new EcommerceQuotation)->getTable(), 'user_id')) {
            $data['user_id'] = $userId;
        }

        $item = EcommerceQuotation::create($data)->load(['product', 'user:id,name,email']);

        try {
            $email = $item->contact_email ?: $item->customer_email ?: optional($item->user)->email;
            if ($email) {
                // Customer-facing confirmation (the customer_qoute_request event below is the admin notice)
                app(\App\Services\EmailNotificationService::class)->sendEvent('quote_submitted', [
                    'customer_name' => $item->customer_name ?: 'Customer',
                    'customer_email' => $email,
                    'quote_number' => $item->quote_number,
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ], $email);
                app(\App\Services\EmailNotificationService::class)->sendEvent('customer_qoute_request', [
                    'customer_name' => $item->customer_name ?: 'Customer',
                    'customer_email' => $email,
                    'quote_number' => $item->quote_number,
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ], $email);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending customer_qoute_request email: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'data' => $this->withoutInternalNotes($request, $item)], 201);
    }

    public function show(Request $request, $id)
    {
        $item = $this->resolveQuotation($request, $id);

        return response()->json(['success' => true, 'data' => $this->withoutInternalNotes($request, $item)]);
    }

    public function update(Request $request, $id)
    {
        $item = $this->resolveQuotation($request, $id);
        $previousStatus = strtolower((string) $item->status);
        $isAdmin = $this->isAdminRequest($request);
        if (! $isAdmin) {
            return $this->customerUpdate($request, $item);
        }

        $rules = [
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_name' => ['sometimes', 'required', 'string', 'max:255'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'customer_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'quantity' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customization' => ['sometimes', 'nullable', 'array'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'status' => ['sometimes', 'required', 'string', 'max:80'],
            'total_estimated' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
        ];

        $rules['quote_number'] = ['sometimes', 'required', 'string', 'max:255'];
        $rules['product_id'] = ['sometimes', 'nullable', 'integer'];

        $validated = $request->validate($rules);
        $newStatus = QuotationService::status((string) ($validated['status'] ?? $item->status));
        if ($newStatus === 'accepted' && $previousStatus !== 'accepted') {
            [$item, $order] = app(QuotationService::class)->accept($item);

            return $this->acceptedAnswer($request, $item, $order);
        }
        if (isset($validated['status'])) {
            $validated['status'] = $newStatus;
        }

        $meta = $item->metadata ?? [];
        if (isset($validated['metadata']) && is_array($validated['metadata'])) {
            $meta = array_merge($meta, $validated['metadata']);
        }
        $validated['metadata'] = $meta;

        $item->update($validated);
        $item->load(['product', 'user:id,name,email']);

        return response()->json(['success' => true, 'data' => $this->withoutInternalNotes($request, $item)]);
    }

    /** What a customer may do with a quote: accept it, decline it, ask for changes or add a note. */
    private function customerUpdate(Request $request, EcommerceQuotation $item)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:accepted,approved,declined,rejected,revision_requested'],
            'customer_note' => ['nullable', 'string', 'max:500'],
            'decline_reason' => ['nullable', 'string', 'max:255'],
            'decline_info' => ['nullable', 'string', 'max:1000'],
            'revision_notes' => ['nullable', 'string', 'max:1000'],
            'revision_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $status = QuotationService::status((string) ($data['status'] ?? ''));
        if ($status === '' && (filled($data['revision_notes'] ?? null) || filled($data['revision_reason'] ?? null))) {
            $status = 'revision_requested';
        }
        $note = trim((string) ($data['customer_note'] ?? ''));

        if ($status === 'accepted') {
            [$item, $order] = app(QuotationService::class)->accept($item, $request->user(), $note);

            return $this->acceptedAnswer($request, $item, $order);
        }
        if ($status === '' && $note === '') {
            throw new OrderRuleException('Nothing to change on this quote.');
        }

        $item = \Illuminate\Support\Facades\DB::transaction(function () use ($item, $status, $note, $data) {
            $item = EcommerceQuotation::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $meta = $item->metadata ?? [];

            if ($status !== '') {
                QuotationService::assertCustomerMay($item, $status);
            }
            $timeline = $meta['timeline'] ?? [];
            $add = function (string $title, string $text, string $icon) use (&$timeline) {
                $timeline[] = ['title' => $title, 'date' => now()->format('M d, Y h:i A'), 'at' => now()->toIso8601String(), 'description' => $text, 'iconType' => $icon];
            };
            if ($note !== '') {
                $meta['customer_notes'] = array_slice(array_merge($meta['customer_notes'] ?? [], [['note' => $note, 'added_at' => now()->toIso8601String()]]), -20);
                $add('Note Added', $note, 'request');
            }
            if ($status === 'declined') {
                $reason = $data['decline_reason'] ?? 'Quote declined by customer';
                $info = $data['decline_info'] ?? null;
                $meta['decline_reason'] = ['reason' => $reason, 'additional_info' => $info, 'declined_at' => now()->toIso8601String()];
                $add('Quote Declined', $reason . ($info ? ': ' . $info : ''), 'decline');
            } elseif ($status === 'revision_requested') {
                $request = [
                    'notes' => $data['revision_notes'] ?? 'Customer requested changes',
                    'reason' => $data['revision_reason'] ?? 'Revision requested',
                    'requested_at' => now()->toIso8601String(),
                    'previous_price' => (float) ($item->quote_price ?? $item->total_estimated),
                ];
                $version = (int) ($meta['version'] ?? 1);
                $meta['latest_revision_request'] = $request;
                $meta['revision_history'] = array_merge($meta['revision_history'] ?? [], [$request + ['version' => $version, 'requested_by' => 'customer']]);
                $add('Revision Requested (v' . $version . ')', $request['notes'], 'request');
            }
            $meta['timeline'] = $timeline;
            $item->update(['metadata' => $meta] + ($status !== '' ? ['status' => $status] : []));

            return $item;
        });
        $item->load(['product', 'user:id,name,email']);

        if ($status === 'revision_requested') {
            try {
                if ($email = $item->contact_email ?: $item->customer_email ?: $item->user?->email) {
                    app(\App\Services\EmailNotificationService::class)->sendEvent('quote_revision_requested', [
                        'customer_name' => $item->customer_name ?: 'Customer',
                        'customer_email' => $email,
                        'quote_number' => $item->quote_number,
                        'revision_notes' => $item->metadata['latest_revision_request']['notes'],
                        'site_name' => config('app.name', 'Mecarvi Embroidery'),
                    ], $email);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed sending quote revision requested email: ' . $e->getMessage());
            }
        }

        return response()->json(['success' => true, 'data' => $this->withoutInternalNotes($request, $item)]);
    }

    private function acceptedAnswer(Request $request, EcommerceQuotation $item, \App\Models\EcommerceOrder $order)
    {
        return response()->json([
            'success' => true,
            'data' => $this->withoutInternalNotes($request, $item->load(['product', 'user:id,name,email'])),
            'order' => ['id' => $order->id, 'order_number' => $order->order_number, 'total_amount' => (float) $order->total_amount, 'payment_status' => $order->payment_status],
        ]);
    }

    /** Only files uploaded through uploadArtwork() are kept: a link typed by a visitor never reaches the admin. */
    private function uploadedArtwork($files): array
    {
        return collect(is_array($files) ? $files : [])
            ->filter(fn ($f) => is_array($f) && is_string($f['url'] ?? null) && preg_match('#^/storage/quote-attachments/requests/[a-f0-9-]{36}\.[a-z0-9]{2,5}$#', $f['url']))
            ->take(10)
            ->map(fn ($f) => ['name' => mb_substr(basename((string) ($f['name'] ?? 'Artwork')), 0, 150), 'url' => $f['url']])
            ->values()->all();
    }

    /** The customer's logo or design file, sent before the quote request itself. */
    public function uploadArtwork(Request $request)
    {
        $request->validate(['file' => \App\Http\Controllers\Api\Admin\AdminQuotationController::FILE_RULES], \App\Http\Controllers\Api\Admin\AdminQuotationController::FILE_MESSAGES);
        $file = $request->file('file');
        $path = $file->storeAs('quote-attachments/requests', Str::uuid() . '.' . strtolower($file->getClientOriginalExtension()), 'public');
        if (! $path) {
            return response()->json(['success' => false, 'message' => 'The file could not be saved. Please try again.'], 500);
        }

        return response()->json(['success' => true, 'data' => ['name' => $file->getClientOriginalName(), 'url' => '/storage/' . $path]], 201);
    }

    public function requestRevision(Request $request, $id)
    {
        $validated = $request->validate([
            'revision_notes' => ['required', 'string', 'max:1000'],
            'revision_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $request->merge([
            'status' => 'revision_requested',
            'revision_notes' => $validated['revision_notes'],
            'revision_reason' => $validated['revision_reason'] ?? 'Customer requested changes',
        ]);

        return $this->update($request, $id);
    }

    public function destroy(Request $request, $id)
    {
        $item = $this->resolveQuotation($request, $id);
        if (! $this->isAdminRequest($request) && strtolower((string) $item->status) !== 'pending') {
            throw new OrderRuleException('Only a request that has not been answered yet can be deleted.');
        }
        $item->delete();

        return response()->json(['success' => true, 'message' => 'Deleted successfully']);
    }

    private function isAdminRequest(Request $request): bool
    {
        $user = $request->user();

        return $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
    }

    /** The admin's internal notes are saved with the quote but must never reach the customer. */
    private function withoutInternalNotes(Request $request, EcommerceQuotation $item): EcommerceQuotation
    {
        $meta = $item->metadata;
        if (! $this->isAdminRequest($request) && is_array($meta)) {
            unset($meta['internal_notes'], $meta['builder_data']['internalNotes']);
            $item->metadata = $meta;
        }

        return $item;
    }

    private function visibleQuery(Request $request): Builder
    {
        $query = EcommerceQuotation::query()->with(['product', 'user:id,name,email']);
        $user = $request->user();

        if ($user && (! method_exists($user, 'isSuperAdmin') || ! $user->isSuperAdmin())) {
            $userEmail = strtolower(trim((string) $user->email));
            $query->where(function ($q) use ($user, $userEmail) {
                $q->where('user_id', $user->id);
                if ($userEmail !== '') {
                    $q->orWhereRaw('LOWER(customer_email) = ?', [$userEmail])
                      ->orWhereRaw('LOWER(contact_email) = ?', [$userEmail]);
                }
            });
        } elseif (! $user) {
            $query->whereRaw('1 = 0'); // quotes are only shown to a signed-in owner
        }

        return $query;
    }

    private function resolveQuotation(Request $request, int|string $id): EcommerceQuotation
    {
        $query = $this->visibleQuery($request);

        if (is_string($id) && str_starts_with($id, 'Q-')) {
            $item = (clone $query)->where('quote_number', $id)->first();
            if ($item) return $item;

            $numId = substr($id, 2);
            if (is_numeric($numId)) {
                $item = (clone $query)->find($numId);
                if ($item) return $item;
            }
        }

        if (is_numeric($id)) {
            return $query->findOrFail($id);
        }

        return $query->where('quote_number', $id)->firstOrFail();
    }

    private function generateQuoteNumber(): string
    {
        do {
            $quoteNumber = 'Q-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));
        } while (EcommerceQuotation::query()->where('quote_number', $quoteNumber)->exists());

        return $quoteNumber;
    }
}
