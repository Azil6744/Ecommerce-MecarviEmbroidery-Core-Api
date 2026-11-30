<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReplacementItem;
use App\Models\EcommerceReturn;
use App\Services\ReplacementNotificationService;
use App\Services\ReplacementSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class EcommerceReplacementController extends Controller
{
    public function __construct(
        protected ReplacementNotificationService $notifications
    ) {}

    /**
     * Public/authenticated replacement policy & configurable settings for customer form.
     */
    public function policy()
    {
        $settings = ReplacementSettingsService::get();

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => (bool) $settings['enabled'],
                'eligibility_window_days' => (int) $settings['eligibility_window_days'],
                'eligible_reasons' => $settings['eligible_reasons'],
                'require_evidence' => (bool) $settings['require_evidence'],
                'max_evidence_files' => (int) $settings['max_evidence_files'],
                'shipping_cost_responsibility' => $settings['shipping_cost_responsibility'],
            ],
        ]);
    }

    /**
     * List authenticated customer's replacement requests.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = EcommerceReplacement::with(['order', 'replacementOrder', 'items', 'messages' => function ($q) {
            $q->where('is_internal', false);
        }])->where('user_id', $user->id)->latest();

        if ($request->filled('status') && strtolower($request->string('status')) !== 'all') {
            $query->where('status', strtolower(str_replace(' ', '_', $request->string('status'))));
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%");
            });
        }

        $perPage = max(1, min((int) $request->input('per_page', 15), 50));
        $paginated = $query->paginate($perPage);
        $paginated->getCollection()->transform(fn (EcommerceReplacement $r) => $this->customerPayload($r));

        return response()->json(['success' => true, 'data' => $paginated]);
    }

    /**
     * Replacement stats for the authenticated customer.
     */
    public function stats(Request $request)
    {
        $userId = $request->user()->id;
        $counts = EcommerceReplacement::where('user_id', $userId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (int) $counts->sum(),
                'pending' => (int) (($counts['pending_review'] ?? 0) + ($counts['under_review'] ?? 0) + ($counts['awaiting_customer_response'] ?? 0) + ($counts['awaiting_product_return'] ?? 0) + ($counts['escalated'] ?? 0)),
                'approved' => (int) (($counts['approved'] ?? 0) + ($counts['partially_approved'] ?? 0)),
                'completed' => (int) ($counts['completed'] ?? 0),
                'declined' => (int) ($counts['declined'] ?? 0),
                'withdrawn' => (int) ($counts['withdrawn'] ?? 0),
                'expired' => (int) ($counts['expired'] ?? 0),
            ],
        ]);
    }

    /**
     * Submit a new full or partial order replacement request with strict backend validation.
     */
    public function store(Request $request)
    {
        $settings = ReplacementSettingsService::get();
        if (empty($settings['enabled'])) {
            return response()->json([
                'success' => false,
                'message' => 'Replacement requests are currently disabled.',
            ], 403);
        }

        $validated = $request->validate([
            'order_id' => ['required_without:order_number'],
            'order_number' => ['required_without:order_id', 'string', 'max:100'],
            'replacement_type' => ['nullable', 'in:same_product,different_product'],
            'reason' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:3000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.reason' => ['nullable', 'string', 'max:255'],
            'items.*.replacement_product_id' => ['nullable', 'integer'],
            'items.*.replacement_product_name' => ['nullable', 'string', 'max:255'],
            'items.*.replacement_sku' => ['nullable', 'string', 'max:255'],
            'items.*.replacement_specs' => ['nullable', 'array'],
            'shipping_address' => ['nullable', 'array'],
            'evidence' => ['nullable'],
        ]);

        if (! ReplacementSettingsService::isReasonEligible($validated['reason'])) {
            return response()->json([
                'success' => false,
                'message' => 'The selected replacement reason is not eligible under current policy.',
            ], 422);
        }

        $user = $request->user();
        $order = $this->resolveOwnedOrder($user->id, $validated['order_id'] ?? $validated['order_number']);
        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found or does not belong to your account.',
            ], 404);
        }

        // Cannot replace a replacement order without eligible delivered status, and verify order status
        $orderStatus = strtolower((string) ($order->order_status ?: $order->status));
        if (! in_array($orderStatus, ['delivered', 'completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only delivered or completed orders are eligible for replacement.',
            ], 422);
        }

        // Eligibility window check (only enforce when delivered_at is recorded, matching return window behavior)
        $windowDays = max(1, (int) ($settings['eligibility_window_days'] ?? 30));
        if ($order->delivered_at && $order->delivered_at->copy()->addDays($windowDays)->isPast()) {
            return response()->json([
                'success' => false,
                'message' => "The {$windowDays}-day replacement eligibility window for this order has expired.",
            ], 422);
        }

        // Collect uploaded evidence files or URLs
        $evidenceUrls = $this->extractEvidence($request);
        $evidenceRequired = ReplacementSettingsService::requiresEvidenceForReason($validated['reason']);
        if ($evidenceRequired && empty($evidenceUrls)) {
            return response()->json([
                'success' => false,
                'message' => 'Supporting evidence (photos/documents) is required for the selected reason.',
            ], 422);
        }

        $maxFiles = max(1, (int) ($settings['max_evidence_files'] ?? 5));
        if (count($evidenceUrls) > $maxFiles) {
            return response()->json([
                'success' => false,
                'message' => "You may upload at most {$maxFiles} supporting evidence files.",
            ], 422);
        }

        // Rate limit per account within configured period
        $maxPerAccount = (int) ($settings['max_requests_per_account'] ?? 5);
        $periodDays = max(1, (int) ($settings['max_requests_period_days'] ?? 90));
        $recentAccountCount = EcommerceReplacement::where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays($periodDays))
            ->whereNotIn('status', [EcommerceReplacement::STATUS_WITHDRAWN])
            ->count();

        $requiresSeniorApproval = false;
        if ($maxPerAccount > 0 && $recentAccountCount >= $maxPerAccount) {
            $requiresSeniorApproval = true;
            $this->flagUserForAbuse($user->id, "Exceeded {$maxPerAccount} replacement requests in {$periodDays} days.");
        }

        // Abuse threshold check (replacements + refunds/disputes)
        $abuseCount = (int) ($settings['abuse_flag_threshold_count'] ?? 4);
        $abuseDays = max(1, (int) ($settings['abuse_flag_period_days'] ?? 60));
        $refundCount = EcommerceReturn::where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays($abuseDays))
            ->count();
        if (($recentAccountCount + $refundCount) >= $abuseCount) {
            $requiresSeniorApproval = true;
            $this->flagUserForAbuse($user->id, 'Excessive replacement/refund/dispute activity.');
        }

        // Validate each requested item against purchased quantities, duplicates, refunds, and prior replacements
        $order->loadMissing('items');
        $orderItemsById = $order->items->keyBy('id');
        $maxPerItem = max(1, (int) ($settings['max_replacements_per_item'] ?? 2));
        $estimatedValue = 0.0;
        $preparedItems = [];

        foreach ($validated['items'] as $reqItem) {
            $orderItemId = (int) $reqItem['order_item_id'];
            /** @var EcommerceOrderItem|null $origItem */
            $origItem = $orderItemsById->get($orderItemId);
            if (! $origItem) {
                return response()->json([
                    'success' => false,
                    'message' => "Order item #{$orderItemId} does not belong to order {$order->order_number}.",
                ], 422);
            }

            // Prevent duplicate open replacement requests for the same affected item
            $hasOpenForItem = EcommerceReplacementItem::where('original_order_item_id', $origItem->id)
                ->whereHas('replacement', function ($q) {
                    $q->whereIn('status', EcommerceReplacement::OPEN_STATUSES);
                })
                ->exists();
            if ($hasOpenForItem) {
                return response()->json([
                    'success' => false,
                    'message' => "An open replacement request already exists for {$origItem->product_name}.",
                ], 422);
            }

            // Prevent replacements for items already refunded for the same issue
            $refundedQty = $this->refundedQtyForItem($order, $origItem);
            if ($refundedQty >= $origItem->quantity) {
                return response()->json([
                    'success' => false,
                    'message' => "{$origItem->product_name} has already been refunded and is not eligible for replacement.",
                ], 422);
            }

            // Prior replacements for this item
            $priorReplacedQty = (int) EcommerceReplacementItem::where('original_order_item_id', $origItem->id)
                ->whereHas('replacement', function ($q) {
                    $q->whereIn('status', [
                        EcommerceReplacement::STATUS_APPROVED,
                        EcommerceReplacement::STATUS_PARTIALLY_APPROVED,
                        EcommerceReplacement::STATUS_COMPLETED,
                    ]);
                })
                ->sum('approved_qty');

            $priorItemRequestsCount = EcommerceReplacementItem::where('original_order_item_id', $origItem->id)
                ->whereHas('replacement', function ($q) {
                    $q->whereIn('status', [
                        EcommerceReplacement::STATUS_APPROVED,
                        EcommerceReplacement::STATUS_PARTIALLY_APPROVED,
                        EcommerceReplacement::STATUS_COMPLETED,
                    ]);
                })
                ->count();

            if ($priorItemRequestsCount >= $maxPerItem) {
                return response()->json([
                    'success' => false,
                    'message' => "Maximum replacements ({$maxPerItem}) reached for {$origItem->product_name}.",
                ], 422);
            }

            if ($priorItemRequestsCount > 0) {
                // Requests to replace previously replaced products require senior admin approval
                $requiresSeniorApproval = true;
            }

            $eligibleQty = max(0, (int) $origItem->quantity - $refundedQty);
            $requestedQty = (int) $reqItem['quantity'];
            if ($requestedQty > $eligibleQty) {
                return response()->json([
                    'success' => false,
                    'message' => "Requested replacement quantity ({$requestedQty}) for {$origItem->product_name} exceeds eligible purchased quantity ({$eligibleQty}).",
                ], 422);
            }

            $unitPrice = (float) $origItem->unit_price;
            $estimatedValue += ($unitPrice * $requestedQty);

            $preparedItems[] = [
                'original_order_item_id' => $origItem->id,
                'product_id' => $origItem->product_id,
                'product_name' => $origItem->product_name,
                'sku' => $origItem->product_sku,
                'specifications' => $origItem->product_options,
                'requested_qty' => $requestedQty,
                'approved_qty' => 0,
                'replacement_product_id' => $reqItem['replacement_product_id'] ?? $origItem->product_id,
                'replacement_product_name' => $reqItem['replacement_product_name'] ?? $origItem->product_name,
                'replacement_sku' => $reqItem['replacement_sku'] ?? $origItem->product_sku,
                'replacement_specs' => $reqItem['replacement_specs'] ?? $origItem->product_options,
                'unit_price' => $unitPrice,
                'reason' => $reqItem['reason'] ?? $validated['reason'],
                'status' => 'pending',
            ];
        }

        // High-value threshold check
        $highValueThreshold = (float) ($settings['high_value_threshold'] ?? 250.00);
        if ($highValueThreshold > 0 && $estimatedValue >= $highValueThreshold) {
            $requiresSeniorApproval = true;
        }

        // Shipping address change detection
        $originalAddress = [
            'name' => $order->customer_name,
            'street' => $order->shipping_address ?? '',
            'city' => $order->shipping_city ?? '',
            'state' => $order->shipping_state ?? '',
            'zip' => $order->shipping_zip ?? '',
            'country' => $order->shipping_country ?? '',
            'phone' => $order->customer_phone ?? '',
        ];
        $submittedAddress = $validated['shipping_address'] ?? null;
        $addressChanged = false;
        if (is_array($submittedAddress) && ! empty($submittedAddress)) {
            $addressChanged = strtolower(trim((string) ($submittedAddress['street'] ?? ''))) !== strtolower(trim((string) $originalAddress['street']))
                || strtolower(trim((string) ($submittedAddress['zip'] ?? ''))) !== strtolower(trim((string) $originalAddress['zip']));
        }

        $replacement = DB::transaction(function () use (
            $user,
            $order,
            $validated,
            $evidenceUrls,
            $originalAddress,
            $submittedAddress,
            $addressChanged,
            $estimatedValue,
            $requiresSeniorApproval,
            $preparedItems,
            $settings
        ) {
            $rep = EcommerceReplacement::create([
                'request_number' => EcommerceReplacement::generateRequestNumber(),
                'user_id' => $user->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $requiresSeniorApproval
                    ? EcommerceReplacement::STATUS_ESCALATED
                    : EcommerceReplacement::STATUS_PENDING_REVIEW,
                'replacement_type' => $validated['replacement_type'] ?? 'same_product',
                'reason' => $validated['reason'],
                'description' => $validated['description'],
                'evidence_urls' => $evidenceUrls,
                'shipping_address' => $submittedAddress ?: $originalAddress,
                'shipping_address_changed' => $addressChanged,
                'shipping_address_verified' => ! $addressChanged,
                'shipping_cost_responsibility' => $settings['shipping_cost_responsibility'] ?? 'company',
                'estimated_value' => $estimatedValue,
                'requires_senior_approval' => $requiresSeniorApproval,
                'escalated_at' => $requiresSeniorApproval ? now() : null,
                'escalation_reason' => $requiresSeniorApproval ? 'Automatically flagged for senior review (value/repeat/account threshold).' : null,
            ]);

            foreach ($preparedItems as $itemData) {
                $rep->items()->create($itemData);
            }

            $rep->recordAudit('submitted', null, [
                'status' => $rep->status,
                'estimated_value' => $estimatedValue,
                'requires_senior_approval' => $requiresSeniorApproval,
                'shipping_address_changed' => $addressChanged,
            ], $user);

            return $rep;
        });

        $this->notifications->notifyCustomer(
            $replacement,
            'submitted',
            "Replacement Request {$replacement->request_number} Submitted",
            "Your replacement request for order {$replacement->order_number} has been received and is {$replacement->statusLabel()}."
        );

        return response()->json([
            'success' => true,
            'message' => 'Replacement request submitted successfully.',
            'data' => $this->customerPayload($replacement->fresh(['order', 'items', 'messages'])),
        ], 201);
    }

    /**
     * Show single replacement request for customer.
     */
    public function show(Request $request, $id)
    {
        $replacement = $this->resolveOwnedReplacement($request->user()->id, $id);
        if (! $replacement) {
            return response()->json(['success' => false, 'message' => 'Replacement request not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->customerPayload($replacement),
        ]);
    }

    /**
     * Customer responds to admin's "Request More Details" inquiry.
     */
    public function respond(Request $request, $id)
    {
        $replacement = $this->resolveOwnedReplacement($request->user()->id, $id);
        if (! $replacement) {
            return response()->json(['success' => false, 'message' => 'Replacement request not found.'], 404);
        }

        if ($replacement->status !== EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE) {
            return response()->json([
                'success' => false,
                'message' => 'This replacement request is not awaiting a customer response.',
            ], 422);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:3000'],
            'evidence' => ['nullable'],
        ]);

        $newEvidence = $this->extractEvidence($request);
        $mergedEvidence = array_values(array_unique(array_merge((array) ($replacement->evidence_urls ?? []), $newEvidence)));

        $oldStatus = $replacement->status;
        $replacement->update([
            'status' => EcommerceReplacement::STATUS_UNDER_REVIEW,
            'evidence_urls' => $mergedEvidence,
            'customer_response_deadline_at' => null,
        ]);

        $replacement->messages()->create([
            'sender_id' => $request->user()->id,
            'sender_role' => 'customer',
            'is_internal' => false,
            'message' => $validated['message'],
            'attachments' => $newEvidence,
        ]);

        $replacement->recordAudit('customer_responded', ['status' => $oldStatus], [
            'status' => EcommerceReplacement::STATUS_UNDER_REVIEW,
            'new_evidence_count' => count($newEvidence),
        ], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'under_review',
            "Response Received for {$replacement->request_number}",
            'Thank you. Your additional details have been submitted and your replacement is back Under Review.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Response submitted successfully.',
            'data' => $this->customerPayload($replacement->fresh(['order', 'items', 'messages'])),
        ]);
    }

    /**
     * Customer uploads return shipping tracking when return of original merchandise is required.
     */
    public function uploadReturnTracking(Request $request, $id)
    {
        $replacement = $this->resolveOwnedReplacement($request->user()->id, $id);
        if (! $replacement) {
            return response()->json(['success' => false, 'message' => 'Replacement request not found.'], 404);
        }

        if ($replacement->status !== EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN) {
            return response()->json([
                'success' => false,
                'message' => 'Return tracking can only be uploaded when status is Awaiting Product Return.',
            ], 422);
        }

        $validated = $request->validate([
            'carrier' => ['required', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:255'],
        ]);

        $replacement->update([
            'return_tracking_carrier' => $validated['carrier'],
            'return_tracking_number' => $validated['tracking_number'],
            'return_shipped_at' => now(),
        ]);

        $replacement->recordAudit('return_tracking_uploaded', null, $validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Return tracking submitted successfully.',
            'data' => $this->customerPayload($replacement->fresh(['order', 'items', 'messages'])),
        ]);
    }

    /**
     * Customer withdraws a pending replacement request.
     */
    public function withdraw(Request $request, $id)
    {
        $replacement = $this->resolveOwnedReplacement($request->user()->id, $id);
        if (! $replacement) {
            return response()->json(['success' => false, 'message' => 'Replacement request not found.'], 404);
        }

        if (! in_array($replacement->status, EcommerceReplacement::WITHDRAWABLE_STATUSES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only pending or awaiting-response replacement requests can be withdrawn.',
            ], 422);
        }

        $oldStatus = $replacement->status;
        $replacement->update([
            'status' => EcommerceReplacement::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
        ]);

        $replacement->recordAudit('withdrawn', ['status' => $oldStatus], [
            'status' => EcommerceReplacement::STATUS_WITHDRAWN,
        ], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'withdrawn',
            "Replacement Request {$replacement->request_number} Withdrawn",
            'Your replacement request has been withdrawn as requested.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Replacement request withdrawn successfully.',
            'data' => $this->customerPayload($replacement->fresh(['order', 'items', 'messages'])),
        ]);
    }

    /**
     * Replacement records cannot be permanently deleted.
     */
    public function destroy()
    {
        return response()->json([
            'success' => false,
            'message' => 'Replacement records cannot be permanently deleted.',
        ], 403);
    }

    private function resolveOwnedOrder(int $userId, string|int $identifier): ?EcommerceOrder
    {
        $idStr = (string) $identifier;
        $clean = ltrim($idStr, '#');

        return EcommerceOrder::where('user_id', $userId)
            ->where(function ($q) use ($identifier, $idStr, $clean) {
                if (is_numeric($identifier)) {
                    $q->where('id', (int) $identifier);
                }
                $q->orWhere('order_number', $idStr)
                    ->orWhere('order_number', '#' . $clean)
                    ->orWhere('order_number', $clean);
            })
            ->first();
    }

    private function resolveOwnedReplacement(int $userId, string|int $id): ?EcommerceReplacement
    {
        $idStr = (string) $id;
        $clean = ltrim($idStr, '#');

        return EcommerceReplacement::with(['order', 'replacementOrder', 'items', 'messages' => function ($q) {
            $q->where('is_internal', false);
        }])
            ->where('user_id', $userId)
            ->where(function ($q) use ($id, $idStr, $clean) {
                if (is_numeric($id)) {
                    $q->where('id', (int) $id);
                }
                $q->orWhere('request_number', $idStr)
                    ->orWhere('request_number', '#' . $clean)
                    ->orWhere('request_number', $clean);
            })
            ->first();
    }

    private function extractEvidence(Request $request): array
    {
        $urls = [];
        foreach (['evidence', 'photos', 'files'] as $field) {
            if ($request->hasFile($field)) {
                $files = is_array($request->file($field)) ? $request->file($field) : [$request->file($field)];
                foreach ($files as $file) {
                    if ($file && $file->isValid()) {
                        $path = $file->store('replacement_evidence', 'public');
                        $urls[] = Storage::url($path);
                    }
                }
            } elseif ($request->filled($field) && is_array($request->input($field))) {
                foreach ($request->input($field) as $entry) {
                    if (is_string($entry) && trim($entry) !== '') {
                        $urls[] = trim($entry);
                    } elseif (is_array($entry) && ! empty($entry['url'])) {
                        $urls[] = (string) $entry['url'];
                    }
                }
            }
        }

        return array_values(array_unique($urls));
    }

    private function refundedQtyForItem(EcommerceOrder $order, EcommerceOrderItem $orderItem): int
    {
        $returns = EcommerceReturn::where('order_id', $order->id)
            ->whereIn(\DB::raw('LOWER(status)'), ['approved', 'completed', 'refunded'])
            ->where(function ($q) {
                $q->whereNull('resolution')
                    ->orWhereNotIn('resolution', ['replacement', 'different_product']);
            })
            ->get();

        $qty = 0;
        foreach ($returns as $ret) {
            foreach ((array) ($ret->return_items ?? []) as $it) {
                if ((int) ($it['order_item_id'] ?? 0) === (int) $orderItem->id) {
                    $qty += (int) ($it['quantity'] ?? 1);
                }
            }
        }

        return $qty;
    }

    private function flagUserForAbuse(int $userId, string $reason): void
    {
        if (Schema::hasColumn('users', 'is_flagged_for_abuse')) {
            \App\Models\User::where('id', $userId)->update([
                'is_flagged_for_abuse' => true,
                'abuse_flag_reason' => $reason,
                'abuse_flagged_at' => now(),
            ]);
        }
    }

    private function customerPayload(EcommerceReplacement $r): array
    {
        return [
            'id' => $r->id,
            'request_number' => $r->request_number,
            'rma_number' => $r->rma_number,
            'order_id' => $r->order_id,
            'order_number' => $r->order_number,
            'replacement_order_id' => $r->replacement_order_id,
            'replacement_order_number' => $r->replacementOrder?->order_number,
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'replacement_type' => $r->replacement_type,
            'reason' => $r->reason,
            'description' => $r->description,
            'evidence_urls' => $r->evidence_urls ?? [],
            'shipping_address' => $r->shipping_address,
            'shipping_cost_responsibility' => $r->shipping_cost_responsibility,
            'require_return' => (bool) $r->require_return,
            'return_tracking_carrier' => $r->return_tracking_carrier,
            'return_tracking_number' => $r->return_tracking_number,
            'return_deadline_at' => optional($r->return_deadline_at)->toIso8601String(),
            'customer_response_deadline_at' => optional($r->customer_response_deadline_at)->toIso8601String(),
            'replacement_tracking_carrier' => $r->replacement_tracking_carrier,
            'replacement_tracking_number' => $r->replacement_tracking_number,
            'decline_reason' => $r->decline_reason,
            'decline_details' => $r->decline_details,
            'items' => $r->items,
            'messages' => $r->messages->where('is_internal', false)->values(),
            'created_at' => optional($r->created_at)->toIso8601String(),
            'updated_at' => optional($r->updated_at)->toIso8601String(),
        ];
    }
}
