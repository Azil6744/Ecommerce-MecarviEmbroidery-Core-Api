<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Exceptions\ReplacementException;
use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReplacement;
use App\Models\User;
use App\Services\ReplacementEligibilityService;
use App\Services\ReplacementEvidenceService;
use App\Services\ReplacementNotificationService;
use App\Services\ReplacementSettingsService;
use App\Support\ReplacementAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EcommerceReplacementController extends Controller
{
    public function __construct(
        protected ReplacementNotificationService $notifications,
        protected ReplacementEligibilityService $eligibility
    ) {}

    /** Replacement policy for the customer form. */
    public function policy()
    {
        $settings = ReplacementSettingsService::get();

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => (bool) $settings['enabled'],
                'eligibility_window_days' => (int) $settings['eligibility_window_days'],
                'eligible_reasons' => array_map(fn ($r) => [
                    'label' => $r['label'],
                    'description' => ReplacementSettingsService::descriptionFor($r),
                    'require_evidence' => ReplacementSettingsService::requiresEvidenceForReason($r['label']),
                    'shipping_responsibility' => ReplacementSettingsService::shippingResponsibilityFor($r['label']),
                ], array_values(array_filter($settings['eligible_reasons'], fn ($r) => ! empty($r['label'])))),
                'require_evidence' => (bool) $settings['require_evidence'],
                'max_evidence_files' => (int) $settings['max_evidence_files'],
                'shipping_cost_responsibility' => $settings['shipping_cost_responsibility'],
            ],
        ]);
    }

    /** What can still be replaced on one order, so the form never offers an item the server would refuse. */
    public function eligibility(Request $request, $order)
    {
        $order = $this->resolveOwnedOrder($request->user(), $order);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found or does not belong to your account.'], 404);
        }
        $settings = ReplacementSettingsService::get();
        $reason = empty($settings['enabled']) ? 'Replacement requests are currently disabled.' : null;
        $flags = [];
        if (! $reason) {
            try {
                $this->eligibility->assertOrderEligible($order, $settings, $flags);
            } catch (ReplacementException $e) {
                $reason = $e->getMessage();
            }
        }

        $items = $order->items->map(function ($item) use ($order, $settings, $reason) {
            $max = 0;
            $why = $reason;
            $flags = [];
            for ($qty = $reason ? 0 : (int) $item->quantity; $qty > 0; $qty--) {
                try {
                    $this->eligibility->assertItemEligible($order, $item, $qty, $settings, $flags);
                    $max = $qty;
                    $why = null;
                    break;
                } catch (ReplacementException $e) {
                    $why = $e->getMessage();
                }
            }

            return [
                'order_item_id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'eligible_qty' => $max,
                'reason' => $why,
            ] + $this->replacementChoices($item);
        })->values();
        $deliveredAt = $order->delivered_at
            ?? $order->statusEvents()->whereIn('status', ['delivered', 'completed'])->oldest()->first()?->created_at;

        return response()->json([
            'success' => true,
            'data' => [
                'eligible' => $items->contains(fn ($i) => $i['eligible_qty'] > 0),
                'reason' => $reason,
                'order_number' => $order->order_number,
                'order_date' => optional($order->order_date ?: $order->created_at)->toDateString(),
                'eligible_until' => $deliveredAt?->copy()->addDays(max(1, (int) $settings['eligibility_window_days']))->toDateString(),
                'shipping_address' => ReplacementAddress::fromOrder($order),
                'items' => $items,
            ],
        ]);
    }

    public function index(Request $request)
    {
        $query = EcommerceReplacement::with(self::relations())->where('user_id', $request->user()->id)->latest();

        if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'all') {
            $query->where('status', strtolower(str_replace(' ', '_', (string) $request->input('status'))));
        }
        if ($request->filled('search')) {
            $search = '%' . strtolower(trim((string) $request->input('search'))) . '%';
            $query->where(function ($q) use ($search) {
                foreach (['request_number', 'order_number', 'reason'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$search]);
                }
            });
        }

        $paginated = $query->paginate(max(1, min((int) $request->input('per_page', 15), 50)));
        $paginated->getCollection()->transform(fn (EcommerceReplacement $r) => $this->customerPayload($r));

        return response()->json(['success' => true, 'data' => $paginated]);
    }

    public function stats(Request $request)
    {
        $counts = EcommerceReplacement::where('user_id', $request->user()->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $sum = fn (array $statuses) => (int) collect($statuses)->sum(fn ($s) => $counts[$s] ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (int) $counts->sum(),
                'pending' => $sum(EcommerceReplacement::OPEN_STATUSES),
                'approved' => $sum(['approved', 'partially_approved']),
                'completed' => $sum(['completed']),
                'declined' => $sum(['declined']),
                'withdrawn' => $sum(['withdrawn']),
                'expired' => $sum(['expired']),
            ],
        ]);
    }

    /** Submit a full or partial order replacement request. */
    public function store(Request $request)
    {
        $settings = ReplacementSettingsService::get();
        if (empty($settings['enabled'])) {
            throw new ReplacementException('Replacement requests are currently disabled.', 403);
        }

        $validated = $request->validate([
            'order_id' => ['required_without:order_number'],
            'order_number' => ['required_without:order_id', 'nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:3000'],
            'item_condition' => ['nullable', \Illuminate\Validation\Rule::in(['new', 'used'])],
            'additional_instructions' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.reason' => ['nullable', 'string', 'max:255'],
            'items.*.replacement_product_id' => ['nullable', 'integer'],
            'items.*.color' => ['nullable', 'string', 'max:60'],
            'items.*.size' => ['nullable', 'string', 'max:60'],
            'shipping_address' => ['nullable', 'array'],
            'shipping_address.street' => ['required_with:shipping_address', 'string', 'max:255'],
            'shipping_address.city' => ['required_with:shipping_address', 'string', 'max:120'],
            'shipping_address.state' => ['nullable', 'string', 'max:120'],
            'shipping_address.zip' => ['required_with:shipping_address', 'string', 'max:20'],
            'shipping_address.country' => ['nullable', 'string', 'max:120'],
            'shipping_address.name' => ['nullable', 'string', 'max:255'],
            'shipping_address.suite' => ['nullable', 'string', 'max:120'],
            'shipping_address.phone' => ['nullable', 'string', 'max:40'],
        ], [
            'items.*.order_item_id.distinct' => 'Each item can only be listed once.',
        ]);

        $reasons = collect($validated['items'])->pluck('reason')->filter()->push($validated['reason'])->unique();
        foreach ($reasons as $reason) {
            if (! ReplacementSettingsService::isReasonEligible($reason)) {
                throw new ReplacementException("The replacement reason \"{$reason}\" is not eligible under current policy.");
            }
        }

        $user = $request->user();
        $order = $this->resolveOwnedOrder($user, $validated['order_id'] ?? $validated['order_number']);
        if (! $order) {
            throw new ReplacementException('Order not found or does not belong to your account.', 404);
        }

        // Check the rules before storing files, then again under a lock below.
        $this->evaluate($user, $order, $validated['items'], $settings);
        $evidence = ReplacementEvidenceService::store($request, max(1, (int) $settings['max_evidence_files']));
        if (! $evidence && $reasons->contains(fn ($r) => ReplacementSettingsService::requiresEvidenceForReason($r))) {
            throw new ReplacementException('Supporting evidence (photos/documents) is required for the selected reason.');
        }

        $replacement = DB::transaction(function () use ($user, $order, $validated, $evidence, $settings, $reasons) {
            // Two requests for the same order wait for each other here.
            EcommerceOrder::whereKey($order->id)->lockForUpdate()->first();
            $result = $this->evaluate($user, $order, $validated['items'], $settings);
            $flags = $result['flags'];

            $original = ReplacementAddress::fromOrder($order);
            $address = $original;
            if (! empty($validated['shipping_address'])) {
                $sent = ReplacementAddress::normalize($validated['shipping_address']);
                $address = array_merge($sent, [
                    'name' => $sent['name'] ?: $original['name'],
                    'phone' => $sent['phone'] ?: $original['phone'],
                    'country' => $sent['country'] ?: $original['country'],
                ]);
            }
            $changed = ReplacementAddress::differs($address, $original);

            $customerPays = $reasons->every(fn ($r) => ReplacementSettingsService::shippingResponsibilityFor($r) === 'customer');
            $expireDays = (int) $settings['request_expiration_days'];

            $rep = EcommerceReplacement::create([
                'request_number' => EcommerceReplacement::generateRequestNumber(),
                'user_id' => $user->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $flags ? EcommerceReplacement::STATUS_ESCALATED : EcommerceReplacement::STATUS_PENDING_REVIEW,
                'replacement_type' => $result['type'],
                'reason' => $validated['reason'],
                'description' => $validated['description'],
                'item_condition' => $validated['item_condition'] ?? null,
                'additional_instructions' => $validated['additional_instructions'] ?? null,
                'evidence_urls' => $evidence,
                'shipping_address' => $address,
                'original_shipping_address' => $original,
                'shipping_address_changed' => $changed,
                'shipping_address_verified' => ! $changed,
                'shipping_cost_responsibility' => $customerPays ? 'customer' : 'company',
                'fulfillment_method' => $order->pickup_location_id ? 'pickup' : 'shipping',
                'estimated_value' => $result['value'],
                'requires_senior_approval' => (bool) $flags,
                'review_flags' => collect($flags)->map(fn ($m, $c) => ['code' => $c, 'message' => $m])->values()->all(),
                'escalated_at' => $flags ? now() : null,
                'escalation_reason' => $flags ? implode(' ', $flags) : null,
                'expires_at' => $expireDays > 0 ? now()->addDays($expireDays) : null,
            ]);
            foreach ($result['items'] as $item) {
                $rep->items()->create($item);
            }
            $result['exception']?->update(['used_at' => now(), 'used_by_replacement_id' => $rep->id]);

            $rep->recordAudit('submitted', null, [
                'status' => $rep->status,
                'estimated_value' => $result['value'],
                'review_flags' => $flags,
                'shipping_address_changed' => $changed,
                'evidence_count' => count($evidence),
            ], $user);

            return $rep;
        });

        $this->notifications->notifyCustomer(
            $replacement,
            'submitted',
            "Replacement Request {$replacement->request_number} Submitted",
            "Your replacement request for order {$replacement->order_number} has been received and is {$replacement->statusLabel()}."
        );

        return $this->respondWith($replacement, 'Replacement request submitted successfully.', 201);
    }

    public function show(Request $request, $id)
    {
        return $this->respondWith($this->findOwned($request, $id));
    }

    /** Customer answers the admin's "Request More Details". */
    public function respond(Request $request, $id)
    {
        $replacement = $this->findOwned($request, $id);
        if ($replacement->status !== EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE) {
            throw new ReplacementException('This replacement request is not awaiting a customer response.');
        }
        if ($replacement->customer_response_deadline_at?->isPast()) {
            throw new ReplacementException('The response deadline for this request has passed.');
        }

        $validated = $request->validate(['message' => ['required', 'string', 'max:3000']]);
        $files = ReplacementEvidenceService::store($request, max(1, (int) ReplacementSettingsService::get()['max_evidence_files']));

        // Additional information returns the request to admin review, or to the senior review it came from.
        $next = $replacement->requires_senior_approval
            ? EcommerceReplacement::STATUS_ESCALATED
            : EcommerceReplacement::STATUS_UNDER_REVIEW;

        DB::transaction(function () use ($replacement, $request, $validated, $files, $next) {
            $this->assertStatusUnchanged($replacement);
            $old = $replacement->status;
            $replacement->update([
                'status' => $next,
                'evidence_urls' => array_values(array_unique(array_merge((array) ($replacement->evidence_urls ?? []), $files))),
                'customer_response_deadline_at' => null,
            ]);
            $this->addMessage($replacement, $request->user(), $validated['message'], $files);
            $replacement->recordAudit('customer_responded', ['status' => $old], ['status' => $next, 'new_evidence_count' => count($files)], $request->user());
        });

        $this->notifications->notifyCustomer(
            $replacement,
            'under_review',
            "Response Received for {$replacement->request_number}",
            "Thank you. Your additional details have been submitted and your replacement is {$replacement->statusLabel()}."
        );

        return $this->respondWith($replacement, 'Response submitted successfully.');
    }

    /** Customer message at any time while the request is open or in progress. */
    public function message(Request $request, $id)
    {
        $replacement = $this->findOwned($request, $id);
        if (! in_array($replacement->status, array_merge(EcommerceReplacement::OPEN_STATUSES, EcommerceReplacement::IN_PROGRESS_STATUSES), true)) {
            throw new ReplacementException('This replacement request is closed.');
        }
        $validated = $request->validate(['message' => ['required', 'string', 'max:3000']]);
        $files = ReplacementEvidenceService::store($request, max(1, (int) ReplacementSettingsService::get()['max_evidence_files']));

        $message = $this->addMessage($replacement, $request->user(), $validated['message'], $files);
        $replacement->recordAudit('customer_message_sent', null, ['message_id' => $message->id], $request->user());

        return $this->respondWith($replacement, 'Message sent.');
    }

    /** Customer uploads return tracking when the original merchandise must come back. */
    public function uploadReturnTracking(Request $request, $id)
    {
        $replacement = $this->findOwned($request, $id);
        if ($replacement->status !== EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN) {
            throw new ReplacementException('Return tracking can only be uploaded when status is Awaiting Product Return.');
        }

        $validated = $request->validate(
            \App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::trackingRules(),
            \App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::trackingMessages()
        );
        $validated['carrier'] = trim($validated['carrier']);
        $validated['tracking_number'] = trim($validated['tracking_number']);

        // A shipping label or receipt is required (JPG, PNG or PDF, up to 5 files of 5 MB).
        $existing = (array) ($replacement->return_shipping_documents ?? []);
        $documents = \App\Services\ReplacementEvidenceService::storeShippingDocuments($request, 5, 'replacement_return_documents');
        if (! $documents && ! $existing) {
            throw new ReplacementException('Please upload your shipping label or receipt.');
        }

        $old = ['carrier' => $replacement->return_tracking_carrier, 'tracking_number' => $replacement->return_tracking_number];
        $replacement->update([
            'return_tracking_carrier' => $validated['carrier'],
            'return_tracking_number' => $validated['tracking_number'],
            'return_shipped_at' => \Illuminate\Support\Carbon::parse($validated['shipping_date']),
            'return_estimated_delivery_at' => ! empty($validated['estimated_delivery']) ? \Illuminate\Support\Carbon::parse($validated['estimated_delivery']) : null,
            'return_shipping_documents' => array_values(array_merge($existing, $documents)),
            'return_declaration_confirmed_at' => now(),
        ]);
        $replacement->recordAudit('return_tracking_uploaded', $old, [
            'carrier' => $validated['carrier'],
            'tracking_number' => $validated['tracking_number'],
            'shipping_date' => $validated['shipping_date'],
            'documents' => count($documents),
        ], $request->user());
        $this->notifications->notifyCustomer(
            $replacement,
            'return_tracking_received',
            "Return Tracking Received for {$replacement->request_number}",
            "We recorded your return shipment ({$validated['carrier']}: {$validated['tracking_number']}). Your replacement continues once we receive the item."
        );

        return $this->respondWith($replacement, 'Return tracking submitted successfully.');
    }

    /** Customer withdraws a request that has not been decided yet. */
    public function withdraw(Request $request, $id)
    {
        $replacement = $this->findOwned($request, $id);
        if (! in_array($replacement->status, EcommerceReplacement::WITHDRAWABLE_STATUSES, true)) {
            throw new ReplacementException('Only requests that have not been decided yet can be withdrawn.');
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:150',
            'details' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($replacement, $request, $validated) {
            $this->assertStatusUnchanged($replacement);
            $old = $replacement->status;
            $replacement->update([
                'status' => EcommerceReplacement::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
                'withdraw_reason' => trim((string) ($validated['reason'] ?? '')) ?: null,
                'withdraw_details' => trim((string) ($validated['details'] ?? '')) ?: null,
            ]);
            $replacement->recordAudit('withdrawn', ['status' => $old], ['status' => $replacement->status], $request->user());
        });

        $this->notifications->notifyCustomer(
            $replacement,
            'withdrawn',
            "Replacement Request {$replacement->request_number} Withdrawn",
            'Your replacement request has been withdrawn as requested.'
        );

        return $this->respondWith($replacement, 'Replacement request withdrawn successfully.');
    }

    public function destroy()
    {
        throw new ReplacementException('Replacement records cannot be permanently deleted.', 403);
    }

    /** Runs every rule. Hard rules throw; limits come back as flags that send the request to a senior admin. */
    private function evaluate(User $user, EcommerceOrder $order, array $requested, array $settings): array
    {
        $flags = [];
        $exception = $this->eligibility->assertOrderEligible($order, $settings, $flags);

        $byId = $order->items()->get()->keyBy('id');
        $value = 0.0;
        $items = [];
        $prices = [];
        $type = 'same_product';
        foreach ($requested as $row) {
            $item = $byId->get((int) $row['order_item_id']);
            if (! $item) {
                throw new ReplacementException("Order item #{$row['order_item_id']} does not belong to order {$order->order_number}.");
            }
            $qty = (int) $row['quantity'];
            $checked = $this->eligibility->assertItemEligible($order, $item, $qty, $settings, $flags);
            $value += $checked['unit_price'] * $qty;
            $choice = $this->chosenReplacement($item, $row);
            if ((int) $choice['id'] !== (int) $item->product_id) {
                $type = 'different_product';
            }
            $difference = round(($choice['price'] - (float) $checked['unit_price']) * $qty, 2);
            if (abs($difference) >= 0.01) {
                $prices[] = "{$item->product_name} to {$choice['name']}: " . ($difference > 0 ? 'customer owes $' : 'customer is owed $') . number_format(abs($difference), 2);
            }
            $items[] = [
                'original_order_item_id' => $item->id,
                'root_order_item_id' => $checked['root']->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'sku' => $item->product_sku,
                'specifications' => $item->product_options,
                'requested_qty' => $qty,
                'approved_qty' => 0,
                'replacement_product_id' => $choice['id'],
                'replacement_product_name' => $choice['name'],
                'replacement_sku' => $choice['sku'],
                'replacement_specs' => $choice['specs'],
                'unit_price' => $checked['unit_price'],
                'reason' => ($row['reason'] ?? null) ?: request()->input('reason'),
                'status' => 'pending',
            ];
        }

        if ($prices) {
            $flags['price_difference'] = 'The chosen replacement costs a different amount (' . implode('; ', $prices) . '). Settle the difference before approving.';
        }

        $threshold = (float) $settings['high_value_threshold'];
        if ($threshold > 0 && $value >= $threshold) {
            $flags['high_value'] = 'The replacement value ($' . number_format($value, 2) . ') needs secondary approval.';
        }
        $flags += $this->eligibility->accountFlags($user, $order, $settings);

        return ['flags' => $flags, 'exception' => $exception, 'items' => $items, 'value' => round($value, 2), 'type' => $type];
    }

    /** Colours, sizes, pictures and stock the customer can pick from for one purchased item. */
    private function replacementChoices(\App\Models\EcommerceOrderItem $item): array
    {
        $options = (array) ($item->product_options ?? []);
        $product = $item->product_id ? \App\Models\Product::find($item->product_id) : null;
        $attrs = (array) ($product?->attributes ?? []);
        $list = function ($value): array {
            if (is_string($value) && str_starts_with(trim($value), '[')) {
                $value = json_decode($value, true);
            }

            return array_values(array_unique(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : (is_array($v) ? trim((string) ($v['name'] ?? $v['label'] ?? '')) : ''), (array) $value))));
        };
        $text = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $color = $text($options['color'] ?? $options['Color'] ?? $options['product_color'] ?? '');
        $size = $text($options['size'] ?? $options['Size'] ?? $options['size_label'] ?? '');
        $colors = $list($attrs['availableColors'] ?? $attrs['available_colors'] ?? []);
        $sizes = $list($attrs['availableSizes'] ?? $attrs['available_sizes'] ?? []);
        $images = [];
        foreach ((array) ($attrs['colorImages'] ?? []) as $ci) {
            $path = is_array($ci) ? ($ci['image'] ?? null) : $ci;
            if (is_string($path) && $path !== '') {
                $images[] = ['color' => is_array($ci) ? $text($ci['color'] ?? '') : '', 'url' => str_starts_with($path, 'http') || str_starts_with($path, '/') ? $path : asset('storage/' . ltrim($path, '/'))];
            }
        }

        return [
            'product_id' => $item->product_id,
            'sku' => $item->product_sku,
            'unit_price' => (float) $item->unit_price,
            'image' => (function () use ($options, $product) {
                $img = $options['image_url'] ?? $options['product_image'] ?? $options['image'] ?? (is_array($product?->images) ? ($product->images[0] ?? null) : null) ?? '';
                $img = is_array($img) ? (string) ($img['url'] ?? '') : (string) $img;

                return $img === '' || preg_match('#^(https?:|data:|/)#', $img) ? $img : asset(str_starts_with($img, 'storage/') ? $img : 'storage/' . $img);
            })(),
            'color' => $color,
            'size' => $size,
            'colors' => $colors ? array_values(array_unique(array_merge($color !== '' ? [$color] : [], $colors))) : [],
            'sizes' => $sizes ? array_values(array_unique(array_merge($size !== '' ? [$size] : [], $sizes))) : [],
            'color_images' => $images,
            'in_stock' => ! $product || $product->stock_quantity === null || (int) $product->stock_quantity > 0,
        ];
    }

    /** The product, colour and size the customer picked; the purchased item when nothing else was chosen. */
    private function chosenReplacement(\App\Models\EcommerceOrderItem $item, array $row): array
    {
        $productId = (int) ($row['replacement_product_id'] ?? 0) ?: (int) $item->product_id;
        $same = $productId === (int) $item->product_id;
        $product = $productId ? \App\Models\Product::find($productId) : null;
        if (! $same && (! $product || ! $product->is_active || $product->is_digital || strtolower((string) $product->product_type) === 'quotation')) {
            throw new ReplacementException('The chosen replacement product is not available.');
        }
        $picked = array_filter(['color' => trim((string) ($row['color'] ?? '')), 'size' => trim((string) ($row['size'] ?? ''))], fn ($v) => $v !== '');
        // The same product keeps its decoration and artwork; a different one starts from its own defaults.
        $specs = $same ? array_merge((array) ($item->product_options ?? []), $picked) : $picked;

        return [
            'id' => $same ? $item->product_id : $product->id,
            'name' => $same ? $item->product_name : $product->name,
            'sku' => $same ? $item->product_sku : $product->sku,
            'specs' => $specs,
            'price' => $same ? (float) $item->unit_price : app(\App\Services\ProductPriceService::class)->base($product),
        ];
    }

    /** Locks the record and makes sure staff did not change it in the meantime. */
    private function assertStatusUnchanged(EcommerceReplacement $replacement): void
    {
        $fresh = EcommerceReplacement::whereKey($replacement->id)->lockForUpdate()->first();
        if (! $fresh || $fresh->status !== $replacement->status) {
            throw new ReplacementException('This request was just updated. Please refresh and try again.', 409);
        }
    }

    private function addMessage(EcommerceReplacement $replacement, User $user, string $text, array $files)
    {
        return $replacement->messages()->create([
            'sender_id' => $user->id,
            'sender_role' => 'customer',
            'is_internal' => false,
            'message' => $text,
            'attachments' => $files,
        ]);
    }

    private static function relations(): array
    {
        return ['order.items.product', 'replacementOrder', 'items.originalOrderItem.product', 'auditLogs', 'messages' => fn ($q) => $q->where('is_internal', false)];
    }

    private function respondWith(EcommerceReplacement $replacement, ?string $message = null, int $status = 200)
    {
        $payload = ['success' => true, 'data' => $this->customerPayload($replacement->fresh(self::relations()))];

        return response()->json($message ? $payload + ['message' => $message] : $payload, $status);
    }

    private function findOwned(Request $request, string|int $id): EcommerceReplacement
    {
        $clean = ltrim((string) $id, '#');
        $found = EcommerceReplacement::with(self::relations())
            ->where('user_id', $request->user()->id)
            ->where(function ($q) use ($clean) {
                if (ctype_digit($clean)) {
                    $q->where('id', (int) $clean);
                }
                $q->orWhereIn('request_number', [$clean, '#' . $clean]);
            })
            ->first();
        if (! $found) {
            throw new ReplacementException('Replacement request not found.', 404);
        }

        return $found;
    }

    /** The customer's own order, or a guest order placed with their email (the same orders their panel lists). */
    private function resolveOwnedOrder(User $user, string|int $identifier): ?EcommerceOrder
    {
        $clean = ltrim((string) $identifier, '#');
        $email = strtolower(trim((string) $user->email));

        return EcommerceOrder::with('items')
            ->where(function ($q) use ($user, $email) {
                $q->where('user_id', $user->id);
                if ($email !== '') {
                    $q->orWhere(fn ($guest) => $guest->whereNull('user_id')->whereRaw('LOWER(customer_email) = ?', [$email]));
                }
            })
            ->where(function ($q) use ($clean) {
                if (ctype_digit($clean)) {
                    $q->where('id', (int) $clean);
                }
                $q->orWhereIn('order_number', [$clean, '#' . $clean]);
            })
            ->first();
    }

    private function customerPayload(EcommerceReplacement $r): array
    {
        $status = $r->status;
        $orderStatus = $r->replacementOrder?->status;
        $inProgress = in_array($status, EcommerceReplacement::IN_PROGRESS_STATUSES, true);

        return [
            'id' => $r->id,
            'request_number' => $r->request_number,
            'rma_number' => $r->rma_number,
            'order_id' => $r->order_id,
            'order_number' => $r->order_number,
            'replacement_order_id' => $r->replacement_order_id,
            'replacement_order_number' => $r->replacementOrder?->order_number,
            'replacement_order_status' => $orderStatus,
            'status' => $status,
            'status_label' => $r->statusLabel(),
            'stage_label' => $inProgress && $orderStatus ? ucwords(str_replace('_', ' ', $orderStatus === 'on_hold_awaiting_return' ? 'awaiting return' : $orderStatus)) : null,
            'reason' => $r->reason,
            'description' => $r->description,
            'item_condition' => $r->item_condition,
            'additional_instructions' => $r->additional_instructions,
            'evidence_urls' => $r->evidence_urls ?? [],
            'shipping_address' => $r->shipping_address,
            'shipping_address_changed' => (bool) $r->shipping_address_changed,
            'shipping_address_verified' => (bool) $r->shipping_address_verified,
            'shipping_cost_responsibility' => $r->shipping_cost_responsibility,
            'shipping_fee' => (float) $r->shipping_fee,
            'shipping_fee_status' => $r->shipping_fee_status ?? 'none',
            'fulfillment_method' => $r->fulfillment_method ?? 'shipping',
            'require_return' => (bool) $r->require_return,
            'return_address' => \App\Services\ReturnSettingsService::address(),
            'return_tracking_carrier' => $r->return_tracking_carrier,
            'return_tracking_number' => $r->return_tracking_number,
            'return_deadline_at' => $r->return_deadline_at?->toIso8601String(),
            'return_received_at' => $r->return_received_at?->toIso8601String(),
            'return_shipped_at' => $r->return_shipped_at?->toIso8601String(),
            'return_estimated_delivery_at' => $r->return_estimated_delivery_at?->toDateString(),
            'return_shipping_documents' => array_values((array) ($r->return_shipping_documents ?? [])),
            'return_tracking_submitted_at' => $r->return_declaration_confirmed_at ? \Illuminate\Support\Carbon::parse($r->return_declaration_confirmed_at)->toIso8601String() : null,
            'return_tracking_files' => \App\Services\ReplacementEvidenceService::describeFiles((array) ($r->return_shipping_documents ?? []), $r->return_declaration_confirmed_at),
            'customer_response_deadline_at' => $r->customer_response_deadline_at?->toIso8601String(),
            'replacement_tracking_carrier' => $r->replacement_tracking_carrier,
            'replacement_tracking_number' => $r->replacement_tracking_number,
            'decline_reason' => $r->decline_reason,
            'decline_details' => $r->decline_details,
            'withdraw_reason' => $r->withdraw_reason,
            'withdraw_details' => $r->withdraw_details,
            'withdrawn_at' => $r->withdrawn_at?->toIso8601String(),
            'order_date' => $r->order?->created_at?->toIso8601String(),
            'can_withdraw' => in_array($status, EcommerceReplacement::WITHDRAWABLE_STATUSES, true),
            'can_respond' => $status === EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE,
            'can_upload_tracking' => $status === EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN,
            'can_message' => $inProgress || in_array($status, EcommerceReplacement::OPEN_STATUSES, true),
            'items' => $r->items->map(fn ($i) => [
                'id' => $i->id,
                'order_item_id' => $i->original_order_item_id,
                'product_name' => $i->product_name,
                'sku' => $i->sku,
                'specifications' => $i->specifications,
                'requested_qty' => (int) $i->requested_qty,
                'approved_qty' => (int) $i->approved_qty,
                'quantity' => (int) ($i->approved_qty ?: $i->requested_qty),
                'unit_price' => (float) $i->unit_price,
                'reason' => $i->reason,
                'status' => $i->status,
                'replacement_product_name' => $i->replacement_product_name,
                'replacement_specs' => $i->replacement_specs,
                'image' => self::itemImage($i),
            ])->values(),
            'messages' => $r->messages->where('is_internal', false)->map(fn ($m) => [
                'id' => $m->id,
                'sender_role' => $m->sender_role,
                'message' => $m->message,
                'attachments' => $m->attachments ?? [],
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'timeline' => $r->auditLogs->sortBy('id')
                ->map(fn ($log) => ['label' => self::timelineLabel($log->action, (array) ($log->new_values ?? [])), 'at' => $log->created_at?->toIso8601String()])
                ->filter(fn ($row) => $row['label'])->values(),
            // Extra details for the customer's Replacement Approved / Denied popups.
            'replacement_type' => $r->items->contains(fn ($i) => $i->replacement_product_id && (int) $i->replacement_product_id !== (int) $i->product_id)
                ? 'different_product'
                : 'same_product',
            'reviewed_at' => optional($r->auditLogs->sortBy('id')->first(fn ($log) => in_array($log->action, ['review_started', 'escalated', 'approved', 'partially_approved', 'declined'], true)))->created_at?->toIso8601String(),
            'order_status_dates' => $r->auditLogs->sortBy('id')
                ->filter(fn ($log) => $log->action === 'order_status_changed' && ! empty(($log->new_values ?? [])['order_status']))
                ->mapWithKeys(fn ($log) => [(string) $log->new_values['order_status'] => $log->created_at?->toIso8601String()])
                ->all() ?: (object) [],
            'replacement_order_created_at' => $r->replacementOrder?->created_at?->toIso8601String(),
            'replacement_shipped_at' => ($r->shipped_at ?? $r->replacementOrder?->shipped_at)?->toIso8601String(),
            'replacement_delivered_at' => $r->replacementOrder?->delivered_at?->toIso8601String(),
            'replacement_estimated_delivery_at' => $r->replacementOrder?->estimated_delivery_at?->toIso8601String(),
            'approved_at' => $r->approved_at?->toIso8601String(),
            'declined_at' => $r->declined_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    public static function itemImage($item): string
    {
        $options = (array) ($item->specifications ?? []);
        $images = $item->originalOrderItem?->product?->images;
        $img = (is_array($images) ? ($images[0] ?? null) : $images) ?: ($options['product_image'] ?? $options['image'] ?? $options['logo_url'] ?? '');
        $img = is_array($img) ? ($img['url'] ?? '') : (string) $img;
        if ($img === '' || preg_match('#^(https?:|data:|/)#', $img)) {
            return $img;
        }

        return asset(str_starts_with($img, 'storage/') ? $img : 'storage/' . $img);
    }

    private static function timelineLabel(string $action, array $new): ?string
    {
        return match ($action) {
            'submitted' => 'Request submitted',
            'review_started' => 'Review started',
            'more_details_requested' => 'More details requested',
            'customer_responded' => 'Your response received',
            'escalated' => 'Escalated to senior management',
            'returned_to_review' => 'Returned to review',
            'approved' => 'Approved',
            'partially_approved' => 'Partially approved',
            'declined' => 'Declined',
            'withdrawn' => 'Withdrawn',
            'expired' => 'Expired',
            'order_generated' => 'Replacement order created',
            'return_tracking_uploaded' => 'Return tracking added',
            'return_received' => 'Returned item received',
            'order_status_changed' => ucfirst(str_replace('_', ' ', (string) ($new['order_status'] ?? ''))) ?: null,
            'completed' => 'Completed',
            default => null,
        };
    }
}
