<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceReplacement;
use App\Models\User;
use App\Services\ReplacementNotificationService;
use App\Services\ReplacementOrderService;
use App\Services\ReplacementSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminReplacementController extends Controller
{
    public function __construct(
        protected ReplacementOrderService $orderService,
        protected ReplacementNotificationService $notifications
    ) {}

    /**
     * Resolve replacement request by ID, request_number, rma_number, or order_number.
     * Never falls back to an unrelated record.
     */
    protected function resolveReplacement($id): EcommerceReplacement
    {
        if ($id instanceof EcommerceReplacement) {
            return $id;
        }

        $idStr = (string) $id;
        $clean = ltrim($idStr, '#');

        $query = EcommerceReplacement::with([
            'user',
            'order.items',
            'replacementOrder',
            'items',
            'messages.sender',
            'auditLogs.actor',
        ]);

        if (is_numeric($id)) {
            $query->where('id', (int) $id);
        } else {
            $query->where(function ($q) use ($idStr, $clean) {
                $q->where('request_number', $idStr)
                    ->orWhere('request_number', '#' . $clean)
                    ->orWhere('request_number', $clean)
                    ->orWhere('rma_number', $idStr)
                    ->orWhere('rma_number', '#' . $clean)
                    ->orWhere('rma_number', $clean)
                    ->orWhere('order_number', $idStr)
                    ->orWhere('order_number', '#' . $clean)
                    ->orWhere('order_number', $clean);
            });
        }

        $found = $query->first();
        if (! $found) {
            abort(404, 'Replacement request not found.');
        }

        return $found;
    }

    /**
     * List replacement requests with filtering, stats, and search.
     */
    public function index(Request $request)
    {
        $query = EcommerceReplacement::with(['user', 'order', 'replacementOrder', 'items']);

        if ($request->filled('status') && ! in_array($request->status, ['All', 'All Statuses', 'all'], true)) {
            $normalized = strtolower(str_replace(' ', '_', trim((string) $request->status)));
            if ($normalized === 'pending') {
                $query->whereIn('status', [
                    EcommerceReplacement::STATUS_PENDING_REVIEW,
                    EcommerceReplacement::STATUS_UNDER_REVIEW,
                    EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE,
                    EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN,
                    EcommerceReplacement::STATUS_ESCALATED,
                ]);
            } else {
                $query->where('status', $normalized);
            }
        }

        if ($request->boolean('escalated_only')) {
            $query->where(function ($q) {
                $q->where('status', EcommerceReplacement::STATUS_ESCALATED)
                    ->orWhere('requires_senior_approval', true);
            });
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'like', "%{$search}%")
                    ->orWhere('rma_number', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $records = $query->orderByDesc('created_at')->paginate(max(1, min((int) $request->input('per_page', 15), 100)));
        $transformed = collect($records->items())->map(fn (EcommerceReplacement $item) => $this->transformReplacement($item));

        return response()->json([
            'success' => true,
            'data' => $transformed,
            'stats' => $this->buildStats(),
            'meta' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
            ],
        ]);
    }

    /**
     * Get replacement statistics.
     */
    public function stats()
    {
        return response()->json([
            'success' => true,
            'data' => $this->buildStats(),
        ]);
    }

    /**
     * Show single replacement request details.
     */
    public function show($id)
    {
        $replacement = $this->resolveReplacement($id);

        return response()->json([
            'success' => true,
            'data' => $this->transformReplacement($replacement),
        ]);
    }

    /**
     * Transition a pending request to Under Review.
     */
    public function startReview(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $oldStatus = $replacement->status;

        if ($oldStatus === EcommerceReplacement::STATUS_PENDING_REVIEW) {
            $replacement->update(['status' => EcommerceReplacement::STATUS_UNDER_REVIEW]);
            $replacement->recordAudit('review_started', ['status' => $oldStatus], ['status' => $replacement->status], $request->user());
            $this->notifications->notifyCustomer(
                $replacement,
                'under_review',
                "Replacement {$replacement->request_number} Under Review",
                'An administrator is now reviewing your replacement request.'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Replacement request marked as Under Review.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Approve or Partially Approve a replacement request and automatically generate the $0.00 replacement order.
     */
    public function approve(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $actor = $request->user();

        if (in_array($replacement->status, [EcommerceReplacement::STATUS_DECLINED, EcommerceReplacement::STATUS_WITHDRAWN, EcommerceReplacement::STATUS_EXPIRED, EcommerceReplacement::STATUS_COMPLETED], true)) {
            return response()->json([
                'success' => false,
                'message' => "Cannot approve a replacement request with status '{$replacement->statusLabel()}'.",
            ], 422);
        }

        // Senior admin gate for escalated, repeat, flagged, or high-value requests
        if (($replacement->requires_senior_approval || $replacement->status === EcommerceReplacement::STATUS_ESCALATED)
            && ! ($actor && method_exists($actor, 'isSuperAdmin') && $actor->isSuperAdmin())) {
            return response()->json([
                'success' => false,
                'message' => 'Senior admin approval is required for this replacement request.',
            ], 403);
        }

        $validated = $request->validate([
            'adminNotes' => 'nullable|string|max:1000',
            'admin_notes' => 'nullable|string|max:1000',
            'rmaNumber' => 'nullable|string|max:100',
            'requireReturn' => 'nullable|boolean',
            'require_return' => 'nullable|boolean',
            'verifyShippingAddress' => 'nullable|boolean',
            'verify_shipping_address' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|integer',
            'items.*.approved_qty' => 'required_with:items|integer|min:0',
            'notifyCustomer' => 'nullable|boolean',
            'notify_customer' => 'nullable|boolean',
        ]);

        // Shipping address change verification check
        $verifyAddress = (bool) ($validated['verifyShippingAddress'] ?? $validated['verify_shipping_address'] ?? false);
        if ($replacement->shipping_address_changed && ! $replacement->shipping_address_verified && ! $verifyAddress) {
            return response()->json([
                'success' => false,
                'message' => 'Shipping address was changed from the original order and must be verified before approval.',
            ], 422);
        }

        $requireReturn = (bool) ($validated['requireReturn'] ?? $validated['require_return'] ?? false);
        $adminNotes = $validated['adminNotes'] ?? $validated['admin_notes'] ?? $request->input('admin_note') ?? $replacement->admin_notes;
        $rmaNumber = $validated['rmaNumber'] ?? $replacement->rma_number ?: ('RMA-' . ltrim($replacement->request_number, '#'));
        $settings = ReplacementSettingsService::get();

        $oldStatus = $replacement->status;

        $isPartial = DB::transaction(function () use ($replacement, $validated, $requireReturn, $verifyAddress, $adminNotes, $rmaNumber, $actor, $settings) {
            $itemApprovals = collect($validated['items'] ?? [])->keyBy('id');
            $partial = false;
            $totalApproved = 0;

            foreach ($replacement->items as $repItem) {
                if ($itemApprovals->has($repItem->id)) {
                    $approvedQty = (int) $itemApprovals->get($repItem->id)['approved_qty'];
                    if ($approvedQty > $repItem->requested_qty) {
                        abort(422, "Approved quantity for {$repItem->product_name} cannot exceed requested quantity ({$repItem->requested_qty}).");
                    }
                } else {
                    $approvedQty = $repItem->requested_qty;
                }

                $itemStatus = $approvedQty === 0
                    ? 'declined'
                    : ($approvedQty < $repItem->requested_qty ? 'partially_approved' : 'approved');

                if ($approvedQty < $repItem->requested_qty) {
                    $partial = true;
                }

                $totalApproved += $approvedQty;
                $repItem->update([
                    'approved_qty' => $approvedQty,
                    'status' => $itemStatus,
                ]);
            }

            if ($totalApproved <= 0) {
                abort(422, 'At least one item must have an approved quantity greater than 0.');
            }

            $finalStatus = $requireReturn
                ? EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN
                : ($partial ? EcommerceReplacement::STATUS_PARTIALLY_APPROVED : EcommerceReplacement::STATUS_APPROVED);

            $returnDays = max(1, (int) ($settings['merchandise_return_deadline_days'] ?? 14));

            $replacement->update([
                'status' => $finalStatus,
                'rma_number' => $rmaNumber,
                'admin_notes' => $adminNotes,
                'require_return' => $requireReturn,
                'return_deadline_at' => $requireReturn ? now()->addDays($returnDays) : null,
                'shipping_address_verified' => $replacement->shipping_address_verified || $verifyAddress,
                'approved_by' => $actor?->id,
                'approved_at' => now(),
            ]);

            $replacement->recordAudit(
                $partial ? 'partially_approved' : 'approved',
                ['status' => $replacement->getOriginal('status')],
                [
                    'status' => $finalStatus,
                    'require_return' => $requireReturn,
                    'rma_number' => $rmaNumber,
                ],
                $actor
            );

            return $partial;
        });

        // Automatically generate separate $0.00 replacement order linked to original order
        $replacementOrder = $this->orderService->createFromReplacement($replacement->fresh(), $actor);

        if ($validated['notifyCustomer'] ?? $validated['notify_customer'] ?? true) {
            $statusWord = $replacement->require_return
                ? 'Approved (Awaiting Product Return)'
                : ($isPartial ? 'Partially Approved' : 'Approved');
            $this->notifications->notifyCustomer(
                $replacement,
                $replacement->status,
                "Replacement {$replacement->request_number} {$statusWord}",
                "Your replacement order {$replacementOrder->order_number} has been created with a \$0.00 balance."
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Replacement request {$replacement->request_number} has been processed.",
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Confirm original merchandise return received and release held replacement order to production.
     */
    public function confirmReturnReceived(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        if ($replacement->status !== EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN) {
            return response()->json([
                'success' => false,
                'message' => 'This replacement is not awaiting a product return.',
            ], 422);
        }

        $isPartial = $replacement->items()->where('status', 'partially_approved')->exists()
            || $replacement->items()->where('approved_qty', 0)->exists();
        $nextStatus = $isPartial ? EcommerceReplacement::STATUS_PARTIALLY_APPROVED : EcommerceReplacement::STATUS_APPROVED;

        $oldStatus = $replacement->status;
        $replacement->update([
            'status' => $nextStatus,
            'return_received_at' => now(),
        ]);

        $this->orderService->releaseForProduction($replacement, $request->user());
        $replacement->recordAudit('return_received', ['status' => $oldStatus], ['status' => $nextStatus], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'return_received',
            "Returned Item Received for {$replacement->request_number}",
            'We have received your returned item and released your replacement order to production.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Return receipt confirmed and replacement order released to production.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Decline replacement request with a mandatory reason.
     */
    public function decline(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'reasonCategory' => 'nullable|string|max:255',
            'declineReason' => 'nullable|string|max:255',
            'decline_reason' => 'nullable|string|max:255',
            'additionalDetails' => 'nullable|string|max:1000',
            'declineDetails' => 'nullable|string|max:1000',
            'decline_details' => 'nullable|string|max:1000',
            'adminNotes' => 'nullable|string|max:1000',
            'notifyCustomer' => 'nullable|boolean',
            'supportingDocuments' => 'nullable|array',
        ]);

        $reason = trim((string) ($validated['decline_reason'] ?? $validated['declineReason'] ?? $validated['reasonCategory'] ?? ''));
        if ($reason === '') {
            return response()->json([
                'success' => false,
                'message' => 'A decline reason is mandatory.',
            ], 422);
        }

        $details = $validated['decline_details'] ?? $validated['additionalDetails'] ?? $validated['declineDetails'] ?? '';
        $oldStatus = $replacement->status;

        $existingDocs = $replacement->supporting_documents ?: [];
        if (! empty($validated['supportingDocuments'])) {
            $existingDocs = array_merge($existingDocs, $validated['supportingDocuments']);
        }

        $replacement->update([
            'status' => EcommerceReplacement::STATUS_DECLINED,
            'decline_reason' => $reason,
            'decline_details' => $details,
            'admin_notes' => $validated['adminNotes'] ?? $replacement->admin_notes,
            'supporting_documents' => $existingDocs,
            'declined_by' => $request->user()?->id,
            'declined_at' => now(),
        ]);

        $replacement->recordAudit('declined', ['status' => $oldStatus], [
            'status' => EcommerceReplacement::STATUS_DECLINED,
            'decline_reason' => $reason,
        ], $request->user());

        if ($validated['notifyCustomer'] ?? true) {
            $this->notifications->notifyCustomer(
                $replacement,
                'declined',
                "Replacement Request {$replacement->request_number} Declined",
                "Your replacement request was declined. Reason: {$reason}"
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Replacement request {$replacement->request_number} has been declined.",
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Request more details/evidence from customer.
     */
    public function requestDetails(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'message' => 'required|string|max:2000',
        ]);

        $settings = ReplacementSettingsService::get();
        $deadlineDays = max(1, (int) ($settings['customer_response_deadline_days'] ?? 7));
        $oldStatus = $replacement->status;

        $replacement->update([
            'status' => EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE,
            'customer_response_deadline_at' => now()->addDays($deadlineDays),
        ]);

        $replacement->messages()->create([
            'sender_id' => $request->user()?->id,
            'sender_role' => 'admin',
            'is_internal' => false,
            'message' => $validated['message'],
        ]);

        $replacement->recordAudit('more_details_requested', ['status' => $oldStatus], [
            'status' => EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE,
            'message' => $validated['message'],
        ], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'awaiting_customer_response',
            "Action Required for Replacement {$replacement->request_number}",
            $validated['message']
        );

        return response()->json([
            'success' => true,
            'message' => 'Requested more details from customer.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Escalate suspicious or high-value replacement request to senior management.
     */
    public function escalate(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'escalated_to' => 'nullable|integer|exists:users,id',
        ]);

        $oldStatus = $replacement->status;
        $replacement->update([
            'status' => EcommerceReplacement::STATUS_ESCALATED,
            'requires_senior_approval' => true,
            'escalated_to' => $validated['escalated_to'] ?? null,
            'escalated_at' => now(),
            'escalation_reason' => $validated['reason'],
        ]);

        $replacement->recordAudit('escalated', ['status' => $oldStatus], [
            'status' => EcommerceReplacement::STATUS_ESCALATED,
            'escalation_reason' => $validated['reason'],
        ], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'escalated',
            "Replacement {$replacement->request_number} Escalated for Review",
            'Your replacement request has been escalated to senior management for final review.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Replacement request escalated to senior management.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Mark replacement order as shipped with carrier & tracking number.
     */
    public function ship(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'carrier' => 'required|string|max:100',
            'trackingNumber' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'sendNotification' => 'nullable|boolean',
        ]);

        $tracking = trim((string) ($validated['tracking_number'] ?? $validated['trackingNumber'] ?? ''));
        if ($tracking === '') {
            return response()->json(['success' => false, 'message' => 'Tracking number is required.'], 422);
        }

        $replacement->update([
            'replacement_tracking_carrier' => $validated['carrier'],
            'replacement_tracking_number' => $tracking,
            'shipped_at' => now(),
        ]);

        if ($replacement->replacementOrder) {
            $replacement->replacementOrder->update([
                'status' => 'shipped',
                'shipped_at' => now(),
            ]);
            $replacement->replacementOrder->recordStatusEvent('shipped', 'Replacement Shipped', "{$validated['carrier']}: {$tracking}", $request->user()?->id);
        }

        $replacement->recordAudit('shipped', null, [
            'carrier' => $validated['carrier'],
            'tracking_number' => $tracking,
        ], $request->user());

        if ($validated['sendNotification'] ?? true) {
            $this->notifications->notifyCustomer(
                $replacement,
                'shipped',
                "Replacement {$replacement->request_number} Shipped",
                "Your replacement has shipped via {$validated['carrier']} (Tracking: {$tracking})."
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Replacement marked as shipped.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Mark replacement request & order as completed.
     */
    public function complete(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $oldStatus = $replacement->status;

        $replacement->update([
            'status' => EcommerceReplacement::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);

        if ($replacement->replacementOrder) {
            $replacement->replacementOrder->update([
                'status' => 'completed',
                'delivered_at' => $replacement->replacementOrder->delivered_at ?: now(),
            ]);
            $replacement->replacementOrder->recordStatusEvent('completed', 'Replacement Completed', 'Replacement delivered/picked up.', $request->user()?->id);
        }

        $replacement->recordAudit('completed', ['status' => $oldStatus], ['status' => EcommerceReplacement::STATUS_COMPLETED], $request->user());

        $this->notifications->notifyCustomer(
            $replacement,
            'completed',
            "Replacement {$replacement->request_number} Completed",
            'Your order replacement has been completed.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Replacement marked as completed.',
            'data' => $this->transformReplacement($replacement->fresh(['user', 'order', 'replacementOrder', 'items', 'messages', 'auditLogs'])),
        ]);
    }

    /**
     * Send admin-to-customer message or private internal note.
     */
    public function sendMessage(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'message' => 'required|string|max:3000',
            'is_internal' => 'nullable|boolean',
        ]);

        $isInternal = (bool) ($validated['is_internal'] ?? false);
        $actor = $request->user();

        $msg = $replacement->messages()->create([
            'sender_id' => $actor?->id,
            'sender_role' => ($actor && method_exists($actor, 'isSuperAdmin') && $actor->isSuperAdmin()) ? 'senior_admin' : 'admin',
            'is_internal' => $isInternal,
            'message' => $validated['message'],
        ]);

        $replacement->recordAudit($isInternal ? 'internal_note_added' : 'message_sent', null, [
            'message_id' => $msg->id,
            'is_internal' => $isInternal,
        ], $actor);

        if (! $isInternal) {
            $this->notifications->notifyCustomer(
                $replacement,
                'message',
                "New Message on Replacement {$replacement->request_number}",
                $validated['message']
            );
        }

        return response()->json([
            'success' => true,
            'message' => $isInternal ? 'Internal note added.' : 'Message sent to customer.',
            'data' => $msg,
        ]);
    }

    /**
     * Update internal admin notes for a replacement request.
     */
    public function updateNote(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $validated = $request->validate([
            'adminNotes' => 'nullable|string|max:1000',
            'admin_notes' => 'nullable|string|max:1000',
            'admin_note' => 'nullable|string|max:1000',
        ]);

        $note = $validated['adminNotes'] ?? $validated['admin_notes'] ?? $validated['admin_note'] ?? '';
        $oldNote = $replacement->admin_notes;

        $replacement->update(['admin_notes' => $note]);
        $replacement->recordAudit('admin_note_updated', ['admin_notes' => $oldNote], ['admin_notes' => $note], $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Admin note updated successfully.',
            'data' => [
                'id' => (string) $replacement->id,
                'adminNotes' => $replacement->admin_notes,
            ],
        ]);
    }

    /**
     * Upload supporting documents for decline/inspection.
     */
    public function uploadSupportingDocs(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);

        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        $path = $request->file('file')->store('replacement_evidence', 'public');
        $url = Storage::url($path);

        $docs = $replacement->supporting_documents ?: [];
        $doc = [
            'id' => 'doc-' . uniqid(),
            'name' => $request->file('file')->getClientOriginalName(),
            'url' => $url,
            'size' => $request->file('file')->getSize(),
            'type' => $request->file('file')->getClientMimeType(),
            'uploadedAt' => now()->toIso8601String(),
        ];
        $docs[] = $doc;

        $replacement->update(['supporting_documents' => $docs]);
        $replacement->recordAudit('supporting_doc_uploaded', null, $doc, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Supporting document uploaded successfully.',
            'data' => [
                'document' => $doc,
                'allDocuments' => $docs,
            ],
        ]);
    }

    public function getSettings()
    {
        return response()->json([
            'success' => true,
            'data' => ReplacementSettingsService::get(),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $saved = ReplacementSettingsService::save($request->all());

        return response()->json([
            'success' => true,
            'message' => 'Replacement settings updated successfully.',
            'data' => $saved,
        ]);
    }

    public function destroy()
    {
        return response()->json([
            'success' => false,
            'message' => 'Replacement records cannot be permanently deleted.',
        ], 403);
    }

    protected function buildStats(): array
    {
        $counts = EcommerceReplacement::selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'totalRequests' => (int) $counts->sum(),
            'pendingReview' => (int) (($counts[EcommerceReplacement::STATUS_PENDING_REVIEW] ?? 0) + ($counts[EcommerceReplacement::STATUS_UNDER_REVIEW] ?? 0)),
            'awaitingCustomerResponse' => (int) ($counts[EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE] ?? 0),
            'awaitingProductReturn' => (int) ($counts[EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN] ?? 0),
            'escalated' => (int) ($counts[EcommerceReplacement::STATUS_ESCALATED] ?? 0),
            'approved' => (int) (($counts[EcommerceReplacement::STATUS_APPROVED] ?? 0) + ($counts[EcommerceReplacement::STATUS_PARTIALLY_APPROVED] ?? 0)),
            'shipped' => (int) EcommerceReplacement::whereNotNull('shipped_at')->count(),
            'completed' => (int) ($counts[EcommerceReplacement::STATUS_COMPLETED] ?? 0),
            'declined' => (int) ($counts[EcommerceReplacement::STATUS_DECLINED] ?? 0),
            'withdrawn' => (int) ($counts[EcommerceReplacement::STATUS_WITHDRAWN] ?? 0),
            'expired' => (int) ($counts[EcommerceReplacement::STATUS_EXPIRED] ?? 0),
        ];
    }

    /**
     * Transform EcommerceReplacement into the UI-compatible structure + full workflow metadata.
     */
    protected function transformReplacement(EcommerceReplacement $r): array
    {
        $user = $r->user;
        $order = $r->order;
        $customerName = $user?->name ?: $order?->customer_name ?: 'Customer';
        $nameParts = preg_split('/\s+/', trim($customerName)) ?: ['C'];
        $initials = count($nameParts) > 1
            ? strtoupper(substr($nameParts[0], 0, 1) . substr(end($nameParts), 0, 1))
            : strtoupper(substr($customerName, 0, 2));

        $statusLabel = $r->shipped_at && in_array($r->status, [EcommerceReplacement::STATUS_APPROVED, EcommerceReplacement::STATUS_PARTIALLY_APPROVED], true)
            ? 'Shipped'
            : $r->statusLabel();

        $photos = collect($r->evidence_urls ?? [])->values()->map(function ($url, $idx) {
            return is_array($url) ? $url : ['id' => 'p' . ($idx + 1), 'url' => $url];
        })->all();

        $items = $r->items->map(function ($it, $idx) use ($photos) {
            $specs = (array) ($it->specifications ?? []);
            $repSpecs = (array) ($it->replacement_specs ?? []);

            return [
                'id' => $it->id,
                'originalOrderItemId' => $it->original_order_item_id,
                'originalProduct' => [
                    'id' => (string) ($it->product_id ?: ('orig-' . ($idx + 1))),
                    'productName' => $it->product_name,
                    'color' => $specs['color'] ?? '',
                    'size' => $specs['size'] ?? '',
                    'quantity' => $it->requested_qty,
                    'approvedQuantity' => $it->approved_qty,
                    'price' => (float) $it->unit_price,
                    'sku' => $it->sku ?? '',
                    'image' => $specs['image'] ?? '',
                ],
                'replacementProduct' => [
                    'id' => (string) ($it->replacement_product_id ?: ('rep-' . ($idx + 1))),
                    'productName' => $it->replacement_product_name ?: $it->product_name,
                    'color' => $repSpecs['color'] ?? $specs['color'] ?? '',
                    'size' => $repSpecs['size'] ?? $specs['size'] ?? '',
                    'quantity' => $it->approved_qty ?: $it->requested_qty,
                    'price' => 0.00,
                    'sku' => $it->replacement_sku ?: ($it->sku ?? ''),
                    'image' => $repSpecs['image'] ?? $specs['image'] ?? '',
                    'inStock' => true,
                ],
                'photos' => $photos,
                'reason' => $it->reason ?: '',
                'status' => $it->status,
            ];
        })->values()->all();

        $firstItem = $items[0] ?? [
            'originalProduct' => ['id' => '', 'productName' => '', 'color' => '', 'size' => '', 'quantity' => 0, 'price' => 0, 'sku' => '', 'image' => ''],
            'replacementProduct' => ['id' => '', 'productName' => '', 'color' => '', 'size' => '', 'quantity' => 0, 'price' => 0, 'sku' => '', 'image' => '', 'inStock' => true],
        ];

        $shipping = is_array($r->shipping_address) ? $r->shipping_address : [];
        $cityStateZip = trim(implode(', ', array_filter([
            $shipping['city'] ?? $order?->shipping_city ?? '',
            $shipping['state'] ?? $order?->shipping_state ?? '',
            $shipping['zip'] ?? $order?->shipping_zip ?? '',
            $shipping['country'] ?? $order?->shipping_country ?? '',
        ])));

        return [
            'id' => (string) $r->id,
            'requestId' => $r->request_number,
            'relatedReturnId' => $r->rma_number ?: '',
            'status' => $statusLabel,
            'statusKey' => $r->status,
            'replacementType' => $r->replacement_type === 'different_product' ? 'Different Product' : 'Same Product',
            'reasonTitle' => $r->reason,
            'customerMessage' => $r->description ?? '',
            'customerExplanation' => $r->description ?? '',
            'requireReturn' => (bool) $r->require_return,
            'requiresSeniorApproval' => (bool) $r->requires_senior_approval,
            'estimatedValue' => (float) $r->estimated_value,
            'shippingAddressChanged' => (bool) $r->shipping_address_changed,
            'shippingAddressVerified' => (bool) $r->shipping_address_verified,
            'shippingCostResponsibility' => $r->shipping_cost_responsibility,
            'replacementOrderId' => $r->replacement_order_id,
            'replacementOrderNumber' => $r->replacementOrder?->order_number,
            'shippingAddress' => [
                'name' => $shipping['name'] ?? $customerName,
                'street' => $shipping['street'] ?? $order?->shipping_address ?? '',
                'cityStateZip' => $cityStateZip,
                'phone' => $shipping['phone'] ?? $user?->phone ?? $order?->customer_phone ?? '',
            ],
            'customer' => [
                'id' => (string) $r->user_id,
                'name' => $customerName,
                'email' => $user?->email ?: $order?->customer_email ?: '',
                'phone' => $user?->phone ?: $order?->customer_phone ?: '',
                'initials' => $initials,
                'location' => $cityStateZip,
                'isFlaggedForAbuse' => (bool) ($user?->is_flagged_for_abuse ?? false),
                'abuseFlagReason' => $user?->abuse_flag_reason,
            ],
            'order' => [
                'orderNumber' => $r->order_number,
                'orderDate' => $order?->created_at ? $order->created_at->format('M d, Y') : '',
                'totalItems' => count($items),
            ],
            'items' => $items,
            'originalProduct' => $firstItem['originalProduct'],
            'replacementProduct' => $firstItem['replacementProduct'],
            'evidencePhotos' => $photos,
            'adminNotes' => $r->admin_notes ?? '',
            'declineReason' => $r->decline_reason ?? '',
            'declineDetails' => $r->decline_details ?? '',
            'escalationReason' => $r->escalation_reason ?? '',
            'supportingDocuments' => $r->supporting_documents ?? [],
            'messages' => $r->relationLoaded('messages') ? $r->messages : [],
            'auditLogs' => $r->relationLoaded('auditLogs') ? $r->auditLogs : [],
            'requestedAt' => $r->created_at ? $r->created_at->format('M d, Y • h:i A') : null,
            'approvedAt' => $r->approved_at ? $r->approved_at->format('M d, Y • h:i A') : null,
            'declinedAt' => $r->declined_at ? $r->declined_at->format('M d, Y • h:i A') : null,
            'shippedAt' => $r->shipped_at ? $r->shipped_at->format('M d, Y • h:i A') : null,
            'completedAt' => $r->completed_at ? $r->completed_at->format('M d, Y • h:i A') : null,
            'rmaNumber' => $r->rma_number ?? '',
            'carrier' => $r->replacement_tracking_carrier ?? '',
            'trackingNumber' => $r->replacement_tracking_number ?? '',
            'returnTrackingCarrier' => $r->return_tracking_carrier ?? '',
            'returnTrackingNumber' => $r->return_tracking_number ?? '',
        ];
    }
}
