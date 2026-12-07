<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\ReplacementException;
use App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController;
use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReplacementAuditLog;
use App\Models\EcommerceReplacementException;
use App\Models\User;
use App\Services\ReplacementEligibilityService;
use App\Services\ReplacementNotificationService;
use App\Services\ReplacementOrderService;
use App\Services\ReplacementSettingsService;
use App\Support\ReplacementAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class AdminReplacementController extends Controller
{
    private const PERMISSION = 'manage-returns-replacements';

    private const VIEW_PERMISSIONS = [self::PERMISSION, 'orders-management', 'view-orders'];

    // Custom staff roles are allowed in by permission, so these routes do not use the admin.only role list.
    public function __construct(
        protected ReplacementOrderService $orderService,
        protected ReplacementNotificationService $notifications,
        protected ReplacementEligibilityService $eligibility
    ) {
        $this->middleware(function ($request, $next) {
            $readOnly = in_array($request->route()->getActionMethod(), ['index', 'stats', 'show', 'getSettings', 'exceptions'], true);
            if (! self::allowed($request->user(), $readOnly ? self::VIEW_PERMISSIONS : [self::PERMISSION])) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to manage replacements.'], 403);
            }

            return $next($request);
        });
    }

    private static function isSenior(?User $user): bool
    {
        return (bool) $user?->isSuperAdmin();
    }

    private static function allowed(?User $user, array $permissions): bool
    {
        if (! $user) {
            return false;
        }
        if (self::isSenior($user)) {
            return true;
        }
        $known = Permission::where('guard_name', 'web')->whereIn('name', $permissions)->pluck('name');
        if ($known->isEmpty()) {
            // Permissions are not set up on this site yet: only full admins may act.
            return $user->hasRole('admin');
        }

        return $known->contains(fn ($name) => $user->hasPermissionTo($name));
    }

    private function requireSenior(Request $request, string $message = 'Senior admin approval is required for this replacement request.'): void
    {
        if (! self::isSenior($request->user())) {
            throw new ReplacementException($message, 403);
        }
    }

    private static function relations(): array
    {
        return ['user', 'order.items', 'order.proofs', 'replacementOrder', 'items.originalOrderItem.product', 'messages.sender', 'auditLogs.actor', 'escalatedAdmin', 'approver', 'decliner'];
    }

    protected function resolveReplacement($id): EcommerceReplacement
    {
        $clean = ltrim((string) $id, '#');
        $found = EcommerceReplacement::with(self::relations())
            ->where(function ($q) use ($clean) {
                if (ctype_digit($clean)) {
                    $q->where('id', (int) $clean);
                } else {
                    $q->whereIn('request_number', [$clean, '#' . $clean])->orWhereIn('rma_number', [$clean, '#' . $clean]);
                }
            })
            ->first();
        if (! $found) {
            throw new ReplacementException('Replacement request not found.', 404);
        }

        return $found;
    }

    /** Runs a change while holding the request, after checking it is still in a status that allows it. */
    private function change($id, array $allowed, string $doing, callable $work): EcommerceReplacement
    {
        return DB::transaction(function () use ($id, $allowed, $doing, $work) {
            $found = $this->resolveReplacement($id);
            EcommerceReplacement::whereKey($found->id)->lockForUpdate()->first();
            $replacement = $found->refresh();
            if (! in_array($replacement->status, $allowed, true)) {
                throw new ReplacementException("Cannot {$doing} a replacement request with status '{$replacement->statusLabel()}'.");
            }
            $work($replacement);

            return $replacement;
        });
    }

    private function done(EcommerceReplacement $replacement, string $message)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $this->transformReplacement($replacement->fresh(self::relations())),
        ]);
    }

    public function index(Request $request)
    {
        $query = EcommerceReplacement::with(['user', 'order.items', 'replacementOrder', 'items.originalOrderItem.product']);

        $status = strtolower(str_replace(' ', '_', trim((string) $request->input('status'))));
        $groups = [
            'pending' => EcommerceReplacement::OPEN_STATUSES,
            'approved_all' => ['approved', 'partially_approved'],
            'declined_all' => EcommerceReplacement::REJECTED_STATUSES,
        ];
        if ($status === 'shipped') {
            $query->whereNotNull('shipped_at')->where('status', '!=', 'completed');
        } elseif (isset($groups[$status])) {
            $query->whereIn('status', $groups[$status]);
        } elseif ($status !== '' && ! in_array($status, ['all', 'all_statuses'], true)) {
            $query->where('status', $status);
        }
        if ($request->boolean('escalated_only')) {
            $query->where(fn ($q) => $q->where('status', EcommerceReplacement::STATUS_ESCALATED)->orWhere('requires_senior_approval', true));
        }
        if ($request->filled('search')) {
            $search = '%' . strtolower(trim((string) $request->search)) . '%';
            $query->where(function ($q) use ($search) {
                foreach (['request_number', 'rma_number', 'order_number', 'reason'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$search]);
                }
                $q->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$search])->orWhereRaw('LOWER(email) LIKE ?', [$search]))
                    ->orWhereHas('items', fn ($i) => $i->whereRaw('LOWER(product_name) LIKE ?', [$search]))
                    ->orWhereHas('replacementOrder', fn ($o) => $o->whereRaw('LOWER(order_number) LIKE ?', [$search]));
            });
        }

        $records = $query->orderByDesc('created_at')->paginate(max(1, min((int) $request->input('per_page', 15), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($records->items())->map(fn (EcommerceReplacement $item) => $this->transformReplacement($item)),
            'stats' => $this->buildStats(),
            'meta' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'can_manage' => self::allowed($request->user(), [self::PERMISSION]),
                'is_senior' => self::isSenior($request->user()),
            ],
        ]);
    }

    public function stats()
    {
        return response()->json(['success' => true, 'data' => $this->buildStats()]);
    }

    public function show($id)
    {
        return response()->json(['success' => true, 'data' => $this->transformReplacement($this->resolveReplacement($id))]);
    }

    public function startReview(Request $request, $id)
    {
        $replacement = $this->change($id, [EcommerceReplacement::STATUS_PENDING_REVIEW], 'start the review of', function ($r) use ($request) {
            $r->update(['status' => EcommerceReplacement::STATUS_UNDER_REVIEW]);
            $r->recordAudit('review_started', ['status' => 'pending_review'], ['status' => $r->status], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'under_review', "Replacement {$replacement->request_number} Under Review", 'An administrator is now reviewing your replacement request.');

        return $this->done($replacement, 'Replacement request marked as Under Review.');
    }

    /** Approve or partially approve, optionally requiring the original merchandise back first. */
    public function approve(Request $request, $id)
    {
        $validated = $request->validate([
            'adminNotes' => 'nullable|string|max:1000',
            'admin_notes' => 'nullable|string|max:1000',
            'rmaNumber' => 'nullable|string|max:100',
            'requireReturn' => 'nullable|boolean',
            'require_return' => 'nullable|boolean',
            'verifyShippingAddress' => 'nullable|boolean',
            'verify_shipping_address' => 'nullable|boolean',
            'fulfillment_method' => 'nullable|in:shipping,pickup',
            'shipping_cost_responsibility' => 'nullable|in:company,customer',
            'shipping_fee' => 'nullable|numeric|min:0|max:10000',
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|integer|distinct',
            'items.*.approved_qty' => 'required_with:items|integer|min:0',
        ]);
        $actor = $request->user();
        $partial = false;

        // The decision and its replacement order are saved together or not at all.
        $replacement = $this->change($id, EcommerceReplacement::DECIDABLE_STATUSES, 'approve', function ($r) use ($request, $validated, $actor, &$partial) {
            $settings = ReplacementSettingsService::get();
            $senior = self::isSenior($actor);
            $r->load(['items.originalOrderItem', 'order.items', 'user']);
            if (! $r->order) {
                throw new ReplacementException('The original order no longer exists, so a replacement cannot be created.');
            }
            EcommerceOrder::whereKey($r->order_id)->lockForUpdate()->first();

            $quantities = collect($validated['items'] ?? [])->pluck('approved_qty', 'id');
            if ($quantities->keys()->diff($r->items->pluck('id'))->isNotEmpty()) {
                throw new ReplacementException('An approved item does not belong to this request.');
            }

            // Anything refunded, returned or replaced since the request was sent is caught here.
            $flags = [];
            $total = 0;
            foreach ($r->items as $item) {
                $qty = (int) $quantities->get($item->id, $item->requested_qty);
                if ($qty > $item->requested_qty) {
                    throw new ReplacementException("Approved quantity for {$item->product_name} cannot exceed requested quantity ({$item->requested_qty}).");
                }
                if ($qty > 0) {
                    if (! $item->originalOrderItem) {
                        throw new ReplacementException("The original item for {$item->product_name} no longer exists.");
                    }
                    $this->eligibility->assertItemEligible($r->order, $item->originalOrderItem, $qty, $settings, $flags, $r->id);
                }
                $partial = $partial || $qty < $item->requested_qty;
                $total += $qty;
                $item->update([
                    'approved_qty' => $qty,
                    'status' => $qty === 0 ? 'declined' : ($qty < $item->requested_qty ? 'partially_approved' : 'approved'),
                ]);
            }
            if ($total <= 0) {
                throw new ReplacementException('Approve at least one item, or decline the request.');
            }
            if (in_array(strtolower((string) $r->order->payment_status), ['refunded', 'voided', 'chargeback'], true)) {
                throw new ReplacementException('The original order has been refunded, so it cannot be replaced.');
            }

            if (($r->requires_senior_approval || $flags || $r->status === EcommerceReplacement::STATUS_ESCALATED) && ! $senior) {
                throw new ReplacementException('Senior admin approval is required for this replacement request.', 403);
            }

            $verify = (bool) ($validated['verifyShippingAddress'] ?? $validated['verify_shipping_address'] ?? false);
            $pickup = ($validated['fulfillment_method'] ?? $r->fulfillment_method) === 'pickup';
            if ($r->shipping_address_changed && ! $r->shipping_address_verified && ! $verify && ! $pickup) {
                throw new ReplacementException('Shipping address was changed from the original order and must be verified before approval.');
            }
            if ($verify && ! $r->shipping_address_verified) {
                $this->markAddressVerified($r, $actor);
            }

            $requireReturn = (bool) ($validated['requireReturn'] ?? $validated['require_return'] ?? $r->require_return);
            $responsibility = $validated['shipping_cost_responsibility'] ?? $r->shipping_cost_responsibility;
            $fee = $responsibility === 'customer' && ! $pickup ? round((float) ($validated['shipping_fee'] ?? 0), 2) : 0.0;
            $rma = ($validated['rmaNumber'] ?? null) ?: $r->rma_number ?: 'RMA-' . ltrim($r->request_number, '#');
            if (EcommerceReplacement::where('rma_number', $rma)->where('id', '!=', $r->id)->exists()) {
                throw new ReplacementException("The RMA number {$rma} is already used by another request.");
            }

            $old = $r->status;
            $r->update([
                'status' => $requireReturn
                    ? EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN
                    : ($partial ? EcommerceReplacement::STATUS_PARTIALLY_APPROVED : EcommerceReplacement::STATUS_APPROVED),
                'rma_number' => $rma,
                'admin_notes' => $validated['adminNotes'] ?? $validated['admin_notes'] ?? $r->admin_notes,
                'require_return' => $requireReturn,
                'return_deadline_at' => $requireReturn ? now()->addDays(max(1, (int) $settings['merchandise_return_deadline_days'])) : null,
                'customer_response_deadline_at' => null,
                'expires_at' => null,
                'fulfillment_method' => $pickup ? 'pickup' : 'shipping',
                'shipping_cost_responsibility' => $responsibility,
                'shipping_fee' => $fee,
                'shipping_fee_status' => $fee > 0 ? 'due' : 'none',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);
            $r->recordAudit($partial ? 'partially_approved' : 'approved', ['status' => $old], [
                'status' => $r->status,
                'require_return' => $requireReturn,
                'rma_number' => $rma,
                'shipping_fee' => $fee,
                'items' => $r->items->map(fn ($i) => ['id' => $i->id, 'requested' => $i->requested_qty, 'approved' => $i->approved_qty])->all(),
                'overridden_restrictions' => collect($r->review_flags ?? [])->pluck('code')->merge(array_keys($flags))->unique()->values()->all(),
            ], $actor);

            $this->orderService->createFromReplacement($r->fresh(), $actor);
        });

        $replacement = $replacement->fresh(self::relations());
        $number = $replacement->replacementOrder?->order_number;
        $word = $partial ? 'Partially Approved' : 'Approved';
        $body = "Your replacement was " . strtolower($word) . ". Replacement order {$number} has been created with a \$0.00 balance.";
        if ($partial) {
            $body .= ' Approved: ' . $replacement->items->where('approved_qty', '>', 0)->map(fn ($i) => "{$i->approved_qty} x {$i->product_name}")->implode(', ') . '.';
        }
        if ($replacement->require_return) {
            $body .= " Please return the original item by {$replacement->return_deadline_at->format('M d, Y')} (RMA {$replacement->rma_number}). Production starts once we receive it.";
        }
        if ($replacement->shipping_fee_status === 'due') {
            $body .= ' A replacement shipping fee of $' . number_format((float) $replacement->shipping_fee, 2) . ' must be paid before it ships.';
        }
        $this->notifications->notifyCustomer($replacement, $replacement->status, "Replacement {$replacement->request_number} {$word}", $body);

        return $this->done($replacement, "Replacement request {$replacement->request_number} has been processed.");
    }

    public function confirmReturnReceived(Request $request, $id)
    {
        $replacement = $this->change($id, [EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN], 'confirm a return for', function ($r) use ($request) {
            $partial = $r->items()->whereColumn('approved_qty', '<', 'requested_qty')->exists();
            $r->update([
                'status' => $partial ? EcommerceReplacement::STATUS_PARTIALLY_APPROVED : EcommerceReplacement::STATUS_APPROVED,
                'return_received_at' => now(),
            ]);
            $this->orderService->releaseForProduction($r, $request->user());
            $r->recordAudit('return_received', ['status' => 'awaiting_product_return'], ['status' => $r->status], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'return_received', "Returned Item Received for {$replacement->request_number}", 'We have received your returned item and released your replacement order to production.');

        return $this->done($replacement, 'Return receipt confirmed and replacement order released to production.');
    }

    /** Decline with a mandatory reason. An approval can be withdrawn by a senior admin until the replacement ships. */
    public function decline(Request $request, $id)
    {
        $validated = $request->validate([
            'reasonCategory' => 'nullable|string|max:255',
            'declineReason' => 'nullable|string|max:255',
            'decline_reason' => 'nullable|string|max:255',
            'additionalDetails' => 'nullable|string|max:1000',
            'declineDetails' => 'nullable|string|max:1000',
            'decline_details' => 'nullable|string|max:1000',
            'adminNotes' => 'nullable|string|max:1000',
        ]);
        $reason = trim((string) ($validated['decline_reason'] ?? $validated['declineReason'] ?? $validated['reasonCategory'] ?? ''));
        if ($reason === '') {
            throw new ReplacementException('A decline reason is mandatory.');
        }
        $details = $validated['decline_details'] ?? $validated['additionalDetails'] ?? $validated['declineDetails'] ?? '';

        $allowed = array_merge(EcommerceReplacement::DECIDABLE_STATUSES, EcommerceReplacement::IN_PROGRESS_STATUSES);
        $replacement = $this->change($id, $allowed, 'decline', function ($r) use ($request, $validated, $reason, $details) {
            $old = $r->status;
            $approved = in_array($old, EcommerceReplacement::IN_PROGRESS_STATUSES, true);
            if ($approved) {
                $this->requireSenior($request, 'Only a senior admin can withdraw an approval.');
                $this->orderService->cancel($r, "Approval withdrawn: {$reason}", $request->user());
            } elseif ($old === EcommerceReplacement::STATUS_ESCALATED) {
                $this->requireSenior($request, 'Only a senior admin can decide an escalated request.');
            }
            $r->update([
                'status' => EcommerceReplacement::STATUS_DECLINED,
                'decline_reason' => $reason,
                'decline_details' => $details,
                'admin_notes' => ($validated['adminNotes'] ?? null) ?: $r->admin_notes,
                'declined_by' => $request->user()->id,
                'declined_at' => now(),
            ]);
            $r->recordAudit('declined', ['status' => $old], ['status' => $r->status, 'decline_reason' => $reason, 'decline_details' => $details, 'approval_withdrawn' => $approved], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'declined', "Replacement Request {$replacement->request_number} Declined", trim("Your replacement request was declined. Reason: {$reason}. {$details}"));

        return $this->done($replacement, "Replacement request {$replacement->request_number} has been declined.");
    }

    public function requestDetails(Request $request, $id)
    {
        $validated = $request->validate(['message' => 'required|string|max:2000']);
        $replacement = $this->change($id, EcommerceReplacement::DECIDABLE_STATUSES, 'request more details for', function ($r) use ($request, $validated) {
            $old = $r->status;
            $days = max(1, (int) ReplacementSettingsService::get()['customer_response_deadline_days']);
            $r->update(['status' => EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE, 'customer_response_deadline_at' => now()->addDays($days)]);
            $r->messages()->create(['sender_id' => $request->user()->id, 'sender_role' => 'admin', 'is_internal' => false, 'message' => $validated['message']]);
            $r->recordAudit('more_details_requested', ['status' => $old], ['status' => $r->status, 'message' => $validated['message']], $request->user());
        });
        $this->notifications->notifyCustomer(
            $replacement,
            'awaiting_customer_response',
            "Action Required for Replacement {$replacement->request_number}",
            $validated['message'] . "\n\nPlease respond by {$replacement->customer_response_deadline_at->format('M d, Y')}."
        );

        return $this->done($replacement, 'Requested more details from customer.');
    }

    public function escalate(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'escalated_to' => 'nullable|integer|exists:users,id',
        ]);
        $from = array_values(array_diff(EcommerceReplacement::DECIDABLE_STATUSES, [EcommerceReplacement::STATUS_ESCALATED]));
        $replacement = $this->change($id, $from, 'escalate', function ($r) use ($request, $validated) {
            if (! empty($validated['escalated_to']) && ! self::isSenior(User::find($validated['escalated_to']))) {
                throw new ReplacementException('A request can only be escalated to a senior admin.');
            }
            $old = $r->status;
            $r->addReviewFlag('escalated_by_staff', $validated['reason']);
            $r->fill([
                'status' => EcommerceReplacement::STATUS_ESCALATED,
                'requires_senior_approval' => true,
                'escalated_to' => $validated['escalated_to'] ?? null,
                'escalated_at' => now(),
                'escalation_reason' => $validated['reason'],
                'customer_response_deadline_at' => null,
            ])->save();
            $r->recordAudit('escalated', ['status' => $old], ['status' => $r->status, 'escalation_reason' => $validated['reason']], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'escalated', "Replacement {$replacement->request_number} Escalated for Review", 'Your replacement request has been escalated to senior management for final review.');

        return $this->done($replacement, 'Replacement request escalated to senior management.');
    }

    /** Senior admin sends an escalated request back to normal review, optionally lifting the senior requirement. */
    public function returnToReview(Request $request, $id)
    {
        $this->requireSenior($request);
        $validated = $request->validate(['note' => 'required|string|max:1000', 'lift_senior_requirement' => 'nullable|boolean']);
        $replacement = $this->change($id, [EcommerceReplacement::STATUS_ESCALATED], 'return to review', function ($r) use ($request, $validated) {
            $lift = (bool) ($validated['lift_senior_requirement'] ?? false);
            $r->update(['status' => EcommerceReplacement::STATUS_UNDER_REVIEW, 'requires_senior_approval' => ! $lift]);
            $r->messages()->create(['sender_id' => $request->user()->id, 'sender_role' => 'senior_admin', 'is_internal' => true, 'message' => $validated['note']]);
            $r->recordAudit('returned_to_review', ['status' => 'escalated'], ['status' => $r->status, 'note' => $validated['note'], 'senior_requirement_lifted' => $lift], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'under_review', "Replacement {$replacement->request_number} Under Review", 'Your replacement request has been returned to review.');

        return $this->done($replacement, 'Request returned to review.');
    }

    public function verifyAddress(Request $request, $id)
    {
        $replacement = $this->change($id, EcommerceReplacement::OPEN_STATUSES, 'verify the address of', function ($r) use ($request) {
            if (! $r->shipping_address_verified) {
                $this->markAddressVerified($r, $request->user());
            }
        });
        $this->notifications->notifyCustomer($replacement, 'updated', "Address Verified for {$replacement->request_number}", 'The new shipping address on your replacement request has been verified.');

        return $this->done($replacement, 'Shipping address verified.');
    }

    private function markAddressVerified(EcommerceReplacement $r, ?User $actor): void
    {
        $r->update(['shipping_address_verified' => true, 'shipping_address_verified_by' => $actor?->id, 'shipping_address_verified_at' => now()]);
        $r->recordAudit('shipping_address_verified', ['address' => $r->original_shipping_address], ['address' => $r->shipping_address], $actor);
    }

    /** Record or waive the shipping fee of a replacement whose shipping the customer pays for. */
    public function shippingFee(Request $request, $id)
    {
        $validated = $request->validate([
            'action' => 'required|in:paid,waived',
            'reference' => 'required|string|max:255',
        ]);
        $replacement = $this->change($id, EcommerceReplacement::IN_PROGRESS_STATUSES, 'update the shipping fee of', function ($r) use ($request, $validated) {
            if ($r->shipping_fee_status !== 'due') {
                throw new ReplacementException('No shipping fee is due on this replacement.');
            }
            if ($validated['action'] === 'waived') {
                $this->requireSenior($request, 'Only a senior admin can waive the shipping fee.');
            }
            $r->update(['shipping_fee_status' => $validated['action'], 'shipping_fee_reference' => $validated['reference']]);
            $r->recordAudit('shipping_fee_' . $validated['action'], ['shipping_fee_status' => 'due'], ['shipping_fee' => $r->shipping_fee, 'reference' => $validated['reference']], $request->user());
        });
        $this->notifications->notifyCustomer($replacement, 'updated', "Shipping Fee Update for {$replacement->request_number}", $validated['action'] === 'paid' ? 'We received your replacement shipping fee.' : 'Your replacement shipping fee has been waived.');

        return $this->done($replacement, 'Shipping fee updated.');
    }

    /** Move the replacement order to its next stage: production, quality control, pickup. */
    public function advance(Request $request, $id)
    {
        $validated = $request->validate(['status' => 'required|in:in_production,processing,quality_control,ready_for_pickup,out_for_delivery']);
        $replacement = $this->change($id, EcommerceReplacement::IN_PROGRESS_STATUSES, 'progress', function ($r) use ($request, $validated) {
            $this->moveOrder($r, $validated['status'], [], $request->user());
        });

        return $this->done($replacement, 'Replacement order updated.');
    }

    public function ship(Request $request, $id)
    {
        $validated = $request->validate([
            'carrier' => 'required|string|max:100',
            'trackingNumber' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
        ]);
        $tracking = trim((string) ($validated['tracking_number'] ?? $validated['trackingNumber'] ?? ''));
        if ($tracking === '') {
            throw new ReplacementException('Tracking number is required.');
        }
        $allowed = [EcommerceReplacement::STATUS_APPROVED, EcommerceReplacement::STATUS_PARTIALLY_APPROVED];
        $replacement = $this->change($id, $allowed, 'ship', function ($r) use ($request, $validated, $tracking) {
            if ($r->shipped_at) {
                throw new ReplacementException('This replacement has already been shipped.');
            }
            $this->moveOrder($r, 'shipped', [
                'tracking_carrier' => $validated['carrier'],
                'tracking_number' => $tracking,
                'shipped_at' => now(),
            ], $request->user());
            $r->refresh()->recordAudit('shipped', null, ['carrier' => $validated['carrier'], 'tracking_number' => $tracking], $request->user());
        });

        return $this->done($replacement, 'Replacement marked as shipped.');
    }

    public function complete(Request $request, $id)
    {
        $allowed = [EcommerceReplacement::STATUS_APPROVED, EcommerceReplacement::STATUS_PARTIALLY_APPROVED];
        $replacement = $this->change($id, $allowed, 'complete', function ($r) use ($request) {
            if (ReplacementOrderService::stageOf($r->replacementOrder?->status) < 4) {
                throw new ReplacementException('The replacement must be shipped or ready for pickup before it can be completed.');
            }
            $this->moveOrder($r, 'completed', ['delivered_at' => $r->replacementOrder->delivered_at ?: now()], $request->user());
        });

        return $this->done($replacement, 'Replacement marked as completed.');
    }

    /** The order model applies the stage rules, updates the request and notifies the customer. */
    private function moveOrder(EcommerceReplacement $r, string $status, array $extra, ?User $actor): void
    {
        $order = $r->replacementOrder()->first();
        if (! $order) {
            throw new ReplacementException('The replacement order could not be found.');
        }
        $order->update(['status' => $status] + $extra);
        $order->recordStatusEvent($status, 'Replacement ' . ucwords(str_replace('_', ' ', $status)), "Request {$r->request_number}", $actor?->id);
    }

    public function sendMessage(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $validated = $request->validate(['message' => 'required|string|max:3000', 'is_internal' => 'nullable|boolean']);
        $internal = (bool) ($validated['is_internal'] ?? false);
        $actor = $request->user();

        $msg = $replacement->messages()->create([
            'sender_id' => $actor->id,
            'sender_role' => self::isSenior($actor) ? 'senior_admin' : 'admin',
            'is_internal' => $internal,
            'message' => $validated['message'],
        ]);
        $replacement->recordAudit($internal ? 'internal_note_added' : 'message_sent', null, ['message_id' => $msg->id, 'message' => $validated['message']], $actor);
        if (! $internal) {
            $this->notifications->notifyCustomer($replacement, 'message', "New Message on Replacement {$replacement->request_number}", $validated['message']);
        }

        return response()->json([
            'success' => true,
            'message' => $internal ? 'Internal note added.' : 'Message sent to customer.',
            'data' => $msg->load('sender:id,name'),
        ]);
    }

    public function updateNote(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $validated = $request->validate([
            'adminNotes' => 'nullable|string|max:1000',
            'admin_notes' => 'nullable|string|max:1000',
            'admin_note' => 'nullable|string|max:1000',
        ]);
        $note = $validated['adminNotes'] ?? $validated['admin_notes'] ?? $validated['admin_note'] ?? '';
        $old = $replacement->admin_notes;
        $replacement->update(['admin_notes' => $note]);
        $replacement->recordAudit('admin_note_updated', ['admin_notes' => $old], ['admin_notes' => $note], $request->user());

        return response()->json(['success' => true, 'message' => 'Admin note updated successfully.', 'data' => ['id' => (string) $replacement->id, 'adminNotes' => $note]]);
    }

    public function uploadSupportingDocs(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $request->validate(['file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240']);
        $file = $request->file('file');
        $doc = [
            'id' => 'doc-' . uniqid(),
            'name' => $file->getClientOriginalName(),
            'url' => asset('storage/' . $file->store('replacement_evidence', 'public')),
            'size' => $file->getSize(),
            'type' => $file->getMimeType(),
            'uploadedAt' => now()->toIso8601String(),
        ];
        $docs = array_merge($replacement->supporting_documents ?: [], [$doc]);
        $replacement->update(['supporting_documents' => $docs]);
        $replacement->recordAudit('supporting_doc_uploaded', null, $doc, $request->user());

        return response()->json(['success' => true, 'message' => 'Supporting document uploaded successfully.', 'data' => ['document' => $doc, 'allDocuments' => $docs]]);
    }

    /** Flag or clear the customer's account. Clearing needs a senior admin. */
    public function accountFlag(Request $request, $id)
    {
        $replacement = $this->resolveReplacement($id);
        $validated = $request->validate(['flagged' => 'required|boolean', 'reason' => 'required|string|max:250']);
        if (! $replacement->user) {
            throw new ReplacementException('This customer account no longer exists.');
        }
        $flag = (bool) $validated['flagged'];
        if (! $flag) {
            $this->requireSenior($request, 'Only a senior admin can clear an account flag.');
        }
        $old = ['is_flagged_for_abuse' => (bool) $replacement->user->is_flagged_for_abuse, 'reason' => $replacement->user->abuse_flag_reason];
        User::where('id', $replacement->user_id)->update($flag
            ? ['is_flagged_for_abuse' => true, 'abuse_flag_reason' => $validated['reason'], 'abuse_flagged_at' => now()]
            : ['is_flagged_for_abuse' => false, 'abuse_flag_reason' => null, 'abuse_flagged_at' => null, 'abuse_flag_cleared_at' => now()]);
        if ($flag && in_array($replacement->status, EcommerceReplacement::DECIDABLE_STATUSES, true)) {
            $replacement->addReviewFlag('flagged_account', "The account is flagged: {$validated['reason']}");
            $replacement->fill(['requires_senior_approval' => true])->save();
        }
        $replacement->recordAudit($flag ? 'account_flagged' : 'account_flag_cleared', $old, ['reason' => $validated['reason']], $request->user());

        return $this->done($replacement, $flag ? 'Account flagged.' : 'Account flag cleared.');
    }

    public function exceptions()
    {
        return response()->json(['success' => true, 'data' => EcommerceReplacementException::latest('id')->limit(50)->get()]);
    }

    /** Senior admin lets one order request a replacement after its eligibility period. */
    public function grantException(Request $request)
    {
        $this->requireSenior($request, 'Only a senior admin can authorize an exception.');
        $validated = $request->validate([
            'order_number' => 'required|string|max:100',
            'reason' => 'required|string|max:1000',
            'valid_days' => 'required|integer|min:1|max:365',
        ]);
        $clean = ltrim(trim($validated['order_number']), '#');
        $order = EcommerceOrder::whereIn('order_number', [$clean, '#' . $clean])->first();
        if (! $order) {
            throw new ReplacementException('Order not found.', 404);
        }
        if (EcommerceReplacementException::activeFor($order->id)) {
            throw new ReplacementException('This order already has an active exception.');
        }
        $exception = EcommerceReplacementException::create([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'reason' => $validated['reason'],
            'granted_by' => $request->user()->id,
            'valid_until' => now()->addDays((int) $validated['valid_days']),
        ]);
        EcommerceReplacementAuditLog::create([
            'actor_id' => $request->user()->id,
            'actor_role' => $request->user()->role,
            'action' => 'exception_granted',
            'new_values' => $exception->only(['order_number', 'reason', 'valid_until']),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['success' => true, 'message' => "Exception authorized for order {$order->order_number}.", 'data' => $exception], 201);
    }

    public function getSettings()
    {
        return response()->json(['success' => true, 'data' => ReplacementSettingsService::get()]);
    }

    public function saveSettings(Request $request)
    {
        $validated = $request->validate(ReplacementSettingsService::rules(), [], ['eligible_reasons.*.label' => 'replacement reason']);

        return response()->json([
            'success' => true,
            'message' => 'Replacement settings updated successfully.',
            'data' => ReplacementSettingsService::save($validated, $request->user()),
        ]);
    }

    public function destroy()
    {
        throw new ReplacementException('Replacement records cannot be permanently deleted.', 403);
    }

    protected function buildStats(): array
    {
        $counts = EcommerceReplacement::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $sum = fn (...$statuses) => (int) collect($statuses)->sum(fn ($s) => $counts[$s] ?? 0);

        return [
            'totalRequests' => (int) $counts->sum(),
            'openRequests' => $sum(...EcommerceReplacement::OPEN_STATUSES),
            'pendingReview' => $sum('pending_review', 'under_review'),
            'awaitingCustomerResponse' => $sum('awaiting_customer_response'),
            'awaitingProductReturn' => $sum('awaiting_product_return'),
            'escalated' => $sum('escalated'),
            'approved' => $sum('approved', 'partially_approved'),
            'shipped' => (int) EcommerceReplacement::whereNotNull('shipped_at')->where('status', '!=', 'completed')->count(),
            'completed' => $sum('completed'),
            'declined' => $sum('declined'),
            'withdrawn' => $sum('withdrawn'),
            'expired' => $sum('expired'),
        ];
    }

    protected function transformReplacement(EcommerceReplacement $r): array
    {
        $user = $r->user;
        $order = $r->order;
        $customerName = $user?->name ?: $order?->customer_name ?: 'Customer';
        $parts = preg_split('/\s+/', trim($customerName)) ?: ['C'];
        $initials = strtoupper(count($parts) > 1 ? substr($parts[0], 0, 1) . substr(end($parts), 0, 1) : substr($customerName, 0, 2));
        $date = fn ($d) => $d ? $d->format('M d, Y • h:i A') : null;

        $photos = collect($r->evidence_urls ?? [])->values()
            ->map(fn ($url, $i) => is_array($url) ? $url : ['id' => 'p' . ($i + 1), 'url' => $url])->all();

        $items = $r->items->map(function ($it) use ($photos) {
            $specs = (array) ($it->specifications ?? []);
            $text = fn ($v) => is_scalar($v) ? (string) $v : '';
            $product = [
                'id' => (string) ($it->product_id ?: 'item-' . $it->id),
                'productName' => $it->product_name,
                'color' => $text($specs['color'] ?? $specs['product_color'] ?? $specs['variant'] ?? ''),
                'size' => $text($specs['size'] ?? $specs['size_label'] ?? ''),
                'quantity' => $it->requested_qty,
                'approvedQuantity' => $it->approved_qty,
                'price' => (float) $it->unit_price,
                'sku' => $it->sku ?? '',
                'image' => EcommerceReplacementController::itemImage($it),
            ];

            return [
                'id' => $it->id,
                'originalOrderItemId' => $it->original_order_item_id,
                'purchasedQuantity' => (int) ($it->originalOrderItem?->quantity ?? 0),
                'originalProduct' => $product,
                'replacementProduct' => self::chosenProduct($it, $product),
                'photos' => $photos,
                'reason' => $it->reason ?: '',
                'status' => $it->status,
            ];
        })->values()->all();
        $empty = ['id' => '', 'productName' => '', 'color' => '', 'size' => '', 'quantity' => 0, 'price' => 0, 'sku' => '', 'image' => '', 'inStock' => true];

        $address = ReplacementAddress::normalize((array) ($r->shipping_address ?? []));
        if ($address['street'] === '') {
            $address = ReplacementAddress::fromOrder($order);
        }
        $show = fn (array $a) => [
            'name' => $a['name'] ?: $customerName,
            'street' => trim($a['street'] . ' ' . $a['suite']),
            'cityStateZip' => ReplacementAddress::cityLine($a),
            'phone' => $a['phone'] ?: (string) ($user?->phone ?: $order?->customer_phone ?: ''),
        ];
        $loaded = fn (string $relation) => $r->relationLoaded($relation) ? $r->{$relation} : collect();

        return [
            'id' => (string) $r->id,
            'requestId' => $r->request_number,
            'relatedReturnId' => $r->rma_number ?: '',
            'status' => $r->statusLabel(),
            'statusKey' => $r->status,
            'orderStage' => $r->replacementOrder?->status,
            'replacementType' => 'Same Product',
            'reasonTitle' => $r->reason,
            'customerMessage' => $r->description ?? '',
            'customerExplanation' => $r->description ?? '',
            'itemCondition' => $r->item_condition,
            'additionalInstructions' => $r->additional_instructions ?? '',
            'requireReturn' => (bool) $r->require_return,
            'requiresSeniorApproval' => (bool) $r->requires_senior_approval,
            'reviewFlags' => $r->review_flags ?? [],
            'estimatedValue' => (float) $r->estimated_value,
            'shippingAddressChanged' => (bool) $r->shipping_address_changed,
            'shippingAddressVerified' => (bool) $r->shipping_address_verified,
            'shippingCostResponsibility' => $r->shipping_cost_responsibility,
            'shippingFee' => (float) $r->shipping_fee,
            'shippingFeeStatus' => $r->shipping_fee_status ?? 'none',
            'fulfillmentMethod' => $r->fulfillment_method ?? 'shipping',
            'replacementOrderId' => $r->replacement_order_id,
            'replacementOrderNumber' => $r->replacementOrder?->order_number,
            'shippingAddress' => $show($address),
            'originalShippingAddress' => $r->original_shipping_address ? $show(ReplacementAddress::normalize($r->original_shipping_address)) : null,
            'customer' => [
                'id' => (string) $r->user_id,
                'name' => $customerName,
                'email' => $user?->email ?: $order?->customer_email ?: '',
                'phone' => $user?->phone ?: $order?->customer_phone ?: '',
                'initials' => $initials,
                'location' => ReplacementAddress::cityLine($address),
                'isFlaggedForAbuse' => (bool) ($user?->is_flagged_for_abuse ?? false),
                'abuseFlagReason' => $user?->abuse_flag_reason,
            ],
            'order' => [
                'id' => $r->order_id,
                'orderNumber' => $r->order_number,
                'orderDate' => $order?->created_at ? $order->created_at->format('M d, Y') : '',
                'totalItems' => count($items),
            ],
            'items' => $items,
            'originalProduct' => $items[0]['originalProduct'] ?? $empty,
            'replacementProduct' => $items[0]['replacementProduct'] ?? $empty,
            'evidencePhotos' => $photos,
            'approvedProofs' => $order && $order->relationLoaded('proofs')
                ? $order->proofs->where('status', 'approved')->map(fn ($p) => ['id' => $p->id, 'title' => $p->title ?: 'Approved proof', 'url' => $p->preview_url ?: $p->file_url])->values()
                : [],
            'adminNotes' => $r->admin_notes ?? '',
            'declineReason' => $r->decline_reason ?? '',
            'declineDetails' => $r->decline_details ?? '',
            'escalationReason' => $r->escalation_reason ?? '',
            'supportingDocuments' => $r->supporting_documents ?? [],
            'messages' => $loaded('messages')->map(fn ($m) => [
                'id' => $m->id, 'sender_role' => $m->sender_role, 'sender_name' => $m->sender?->name, 'is_internal' => $m->is_internal,
                'message' => $m->message, 'attachments' => $m->attachments ?? [], 'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'auditLogs' => $loaded('auditLogs')->map(fn ($l) => [
                'id' => $l->id, 'action' => $l->action, 'actor_name' => $l->actor?->name, 'actor_role' => $l->actor_role,
                'old_values' => $l->old_values, 'new_values' => $l->new_values, 'ip_address' => $l->ip_address, 'created_at' => $l->created_at?->toIso8601String(),
            ])->values(),
            'requestedAt' => $date($r->created_at),
            'approvedAt' => $date($r->approved_at),
            'declinedAt' => $date($r->declined_at),
            'shippedAt' => $date($r->shipped_at),
            'completedAt' => $date($r->completed_at),
            'returnDeadlineAt' => $date($r->return_deadline_at),
            'responseDeadlineAt' => $date($r->customer_response_deadline_at),
            'rmaNumber' => $r->rma_number ?? '',
            'carrier' => $r->replacement_tracking_carrier ?? '',
            'trackingNumber' => $r->replacement_tracking_number ?? '',
            'returnTrackingCarrier' => $r->return_tracking_carrier ?? '',
            'returnTrackingNumber' => $r->return_tracking_number ?? '',
            'returnTrackingDetails' => $r->return_tracking_number ? [
                'orderNumber' => $r->order_number ?: ($r->order?->order_number ?? ''),
                'rmaNumber' => $r->rma_number ?? '',
                'submittedAt' => $r->return_declaration_confirmed_at?->toIso8601String(),
                'carrier' => $r->return_tracking_carrier,
                'trackingNumber' => $r->return_tracking_number,
                'shippingDate' => $r->return_shipped_at?->toDateString(),
                'estimatedDelivery' => $r->return_estimated_delivery_at?->toDateString(),
                'files' => \App\Services\ReplacementEvidenceService::describeFiles((array) ($r->return_shipping_documents ?? []), $r->return_declaration_confirmed_at),
                'declarationConfirmed' => (bool) $r->return_declaration_confirmed_at,
            ] : null,
        ];
    }

    /** What the customer asked to receive: another product, colour or size, or the purchased item. */
    private static function chosenProduct(\App\Models\EcommerceReplacementItem $it, array $original): array
    {
        $specs = (array) ($it->replacement_specs ?? []);
        $text = fn ($v) => is_scalar($v) ? (string) $v : '';
        $other = $it->replacement_product_id && (int) $it->replacement_product_id !== (int) $it->product_id;
        $product = $other ? \App\Models\Product::find($it->replacement_product_id) : null;

        return array_merge($original, [
            'id' => (string) ($it->replacement_product_id ?: $original['id']),
            'productName' => $it->replacement_product_name ?: $original['productName'],
            'sku' => $it->replacement_sku ?? $original['sku'],
            'color' => $text($specs['color'] ?? $specs['product_color'] ?? '') ?: ($other ? '' : $original['color']),
            'size' => $text($specs['size'] ?? $specs['size_label'] ?? '') ?: ($other ? '' : $original['size']),
            'image' => $product?->image_url ?: $original['image'],
            'quantity' => $it->approved_qty ?: $it->requested_qty,
            'price' => 0.00,
            'inStock' => ! $product || $product->stock_quantity === null || (int) $product->stock_quantity > 0,
        ]);
    }
}
