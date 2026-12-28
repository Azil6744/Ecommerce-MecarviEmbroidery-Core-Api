<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderStatusEvent;
use App\Support\OrderStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The rules of a manual order status change: which statuses an admin may choose, what each one needs
 * (details, tracking, delivery confirmation) and the private files kept with the history.
 */
class OrderStatusService
{
    /** Payment states that let an order go into production. */
    public const PAID = ['paid', 'complimentary', 'free', 'partially_refunded'];

    public const DELIVERED_BY = [
        'UPS – Ground', 'UPS – 2nd Day Air', 'UPS – Next Day Air',
        'FedEx – Ground', 'FedEx – Home Delivery', 'FedEx – 2Day', 'FedEx – Overnight',
        'USPS – Ground Advantage', 'USPS – Priority Mail', 'USPS – Priority Mail Express',
        'DHL – Express Worldwide', 'DHL – Economy',
        'Local Delivery (Mecarvi Driver)', 'Courier Service', 'Other',
    ];

    /** The statuses the admin may choose now; a blocked one carries the reason it is not available yet. */
    public static function options(EcommerceOrder $order): array
    {
        $method = OrderStatus::fulfillmentMethod($order);
        $heldFrom = ((array) ($order->metadata ?? []))['status_before_hold'] ?? null;
        $current = OrderStatus::normalize($order->status);

        $options = array_map(fn ($to) => [
            'value' => $to,
            'label' => OrderStatus::label($to),
            'blocked_reason' => self::blockedReason($order, $to),
            'requires_tracking' => self::needsTracking($order, $to),
            'requires_delivery_confirmation' => $to === OrderStatus::DELIVERED,
        ], $order->is_replacement ? self::replacementOptions($order) : OrderStatus::nextFor($current, $method, $heldFrom));
        // Always offered; the verification form itself says when an order cannot be verified.
        if (! $order->is_replacement) {
            $options[] = ['value' => 'order_verification', 'label' => 'Order Verification', 'blocked_reason' => null, 'requires_tracking' => false, 'requires_delivery_confirmation' => false, 'requires_verification' => true];
        }

        return $options;
    }

    /** Every entry of the status list, in the order of the design. "Order Verification" starts a verification request. */
    public static function allStatuses(): array
    {
        $list = [];
        foreach (OrderStatus::LABELS as $value => $label) {
            $list[] = ['value' => $value, 'label' => $label];
            if ($value === OrderStatus::COMPLETED) {
                $list[] = ['value' => 'order_verification', 'label' => 'Order Verification'];
            }
        }

        return $list;
    }

    /** An order can be sent for verification until it is produced, unless a verification is already open. */
    public static function canVerify(EcommerceOrder $order): bool
    {
        try {
            OrderVerificationService::assertCanStart($order);
        } catch (\Throwable $e) {
            return false;
        }

        return ! \App\Models\EcommerceOrderVerification::where('order_id', $order->id)->whereIn('status', OrderVerificationService::OPEN)->exists();
    }

    /** Throws when the order may not move to $to now. */
    public static function assertAllowed(EcommerceOrder $order, string $to): void
    {
        $from = OrderStatus::normalize($order->status);
        if ($from === $to) {
            throw new OrderRuleException('The order is already ' . OrderStatus::label($to) . '.');
        }
        $allowed = array_column(self::options($order), 'value');
        if (! in_array($to, $allowed, true)) {
            throw new OrderRuleException('An order that is ' . OrderStatus::label($from) . ' cannot be changed to ' . OrderStatus::label($to) . '.'
                . ($allowed ? ' Next: ' . implode(', ', array_map([OrderStatus::class, 'label'], $allowed)) . '.' : ''));
        }
        if ($why = self::blockedReason($order, $to)) {
            throw new OrderRuleException($why);
        }
    }

    public static function needsTracking(EcommerceOrder $order, string $to): bool
    {
        return $to === OrderStatus::SHIPPED
            || ($to === OrderStatus::PARTIALLY_FULFILLED && OrderStatus::fulfillmentMethod($order) === 'shipping');
    }

    /** No status is blocked: the admin decides. (Kept as the single place for any future gate.) */
    private static function blockedReason(EcommerceOrder $order, string $to): ?string
    {
        return null;
    }

    /** Statuses in which a proof (sent, answered) moves the order by itself. */
    private const PROOF_STAGE = [OrderStatus::PROCESSING, OrderStatus::PROOF_REQUIRED, OrderStatus::PROOF_SENT, OrderStatus::AWAITING_PROOF_APPROVAL];

    /**
     * Order proofs move the order while it is in its proof stage: a proof sent → Order Proof Sent,
     * approved by the customer → Confirmed, rejected or sent back for changes → Order Proof Required.
     * Logged as a system change; the proof step itself is logged with who did it.
     */
    public static function followProof(?EcommerceOrder $order, string $event): void
    {
        if (! $order || $order->is_replacement) {
            return;
        }
        $from = OrderStatus::normalize($order->status);
        $to = match ($event) {
            'sent' => OrderStatus::PROOF_SENT,
            'approved' => self::proofPending($order) ? null : OrderStatus::CONFIRMED,
            'changes' => in_array($from, [OrderStatus::PROOF_SENT, OrderStatus::AWAITING_PROOF_APPROVAL], true) ? OrderStatus::PROOF_REQUIRED : null,
            default => null,
        };
        if (! $to || $from === $to || ! in_array($from, self::PROOF_STAGE, true)) {
            return;
        }
        try {
            $order->update(['status' => $to]);
            $order->statusEvents()->create([
                'user_id' => null,
                'status' => $to,
                'previous_status' => $from,
                'label' => OrderStatus::label($to),
                'note' => match ($event) {
                    'sent' => 'The order proof was sent to the customer for approval.',
                    'approved' => 'The customer approved the order proof.',
                    default => 'The customer asked for changes to the order proof. A new proof is needed.',
                },
            ]);
        } catch (\Throwable $e) {
            // e.g. a verification hold: the order stays where it is; staff move it by hand.
            \Illuminate\Support\Facades\Log::info("Order {$order->order_number} did not follow its proof ({$event}): " . $e->getMessage());
        }
    }

    /** A proof was sent and the latest one is not approved. */
    private static function proofPending(EcommerceOrder $order): bool
    {
        $latest = $order->proofs()->whereNotIn('status', ['draft'])->latest('id')->first();

        return $latest !== null && strtolower((string) $latest->status) !== 'approved';
    }

    /** Replacement orders keep their own stage rules (see ReplacementOrderService). */
    private static function replacementOptions(EcommerceOrder $order): array
    {
        $service = app(ReplacementOrderService::class);

        return array_values(array_filter(array_keys(OrderStatus::LABELS), function ($to) use ($order, $service) {
            if ($to === OrderStatus::ON_HOLD || $to === OrderStatus::CANCELLED) {
                return false; // held and cancelled through the replacement request
            }
            try {
                $service->assertTransition($order, (string) $order->status, $to);

                return OrderStatus::normalize($order->status) !== $to;
            } catch (\Throwable $e) {
                return false;
            }
        }));
    }

    /** Keeps a status attachment or proof of delivery as a private file. */
    public static function storeFile(EcommerceOrder $order, UploadedFile $file, string $kind): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $path = $file->storeAs("order-status/{$order->id}", $kind . '-' . Str::random(24) . '.' . $ext, 'local');

        return [
            'path' => $path,
            'name' => Str::limit($file->getClientOriginalName(), 180, ''),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }

    /** A link to a private order file that works for 30 minutes. The stored path never leaves the server. */
    public static function fileUrl(EcommerceOrder $order, ?string $path): ?string
    {
        if (! $path || ! str_starts_with($path, "order-status/{$order->id}/")) {
            return null;
        }

        return url(URL::temporarySignedRoute('order-status.file', now()->addMinutes(30), [
            'order' => $order->id, 'file' => basename($path),
        ], false));
    }

    public static function fileResponse(EcommerceOrder $order, string $file)
    {
        $path = "order-status/{$order->id}/" . basename($file);
        if (! Storage::disk('local')->exists($path)) {
            throw new OrderRuleException('File not found.', 404);
        }

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    /** The delivery confirmation as the admin popup shows it. */
    public static function deliveryPayload(EcommerceOrder $order): ?array
    {
        $d = ((array) ($order->metadata ?? []))['delivery_confirmation'] ?? null;
        if (! is_array($d)) {
            return null;
        }
        $proof = $d['proof'] ?? null;

        return [
            'delivery_date' => $d['delivery_date'] ?? null,
            'delivery_time' => $d['delivery_time'] ?? null,
            'timezone' => $d['timezone'] ?? null,
            'delivered_at' => $d['delivered_at'] ?? null,
            'delivered_by' => $d['delivered_by'] ?? null,
            'tracking_number' => $d['tracking_number'] ?? null,
            'signed_by' => $d['signed_by'] ?? null,
            'packages_delivered' => $d['packages_delivered'] ?? null,
            'confirmation' => $d['confirmation'] ?? 'confirmed',
            'notes' => $d['notes'] ?? null,
            'confirmed_by' => $d['confirmed_by'] ?? null,
            'confirmed_at' => $d['confirmed_at'] ?? null,
            'proof' => is_array($proof) ? [
                'name' => $proof['name'] ?? 'Proof of delivery',
                'mime' => $proof['mime'] ?? null,
                'size' => $proof['size'] ?? null,
                'url' => self::fileUrl($order, $proof['path'] ?? null),
            ] : null,
        ];
    }

    /** Everything the admin status popups need, added to the admin order payload. */
    public static function adminExtras(EcommerceOrder $order): array
    {
        $meta = (array) ($order->metadata ?? []);
        $method = OrderStatus::fulfillmentMethod($order);
        $file = fn ($f) => is_array($f) && ! empty($f['path']) ? [
            'name' => $f['name'] ?? 'File', 'mime' => $f['mime'] ?? null, 'size' => $f['size'] ?? null, 'url' => self::fileUrl($order, $f['path']),
        ] : null;
        $hold = is_array($meta['hold'] ?? null) ? $meta['hold'] : null;
        if ($hold) {
            $hold['attachment'] = $file($hold['attachment'] ?? null);
            $hold['active'] = OrderStatus::normalize($order->status) === OrderStatus::ON_HOLD && empty($hold['release']);
            $hold['held_from_label'] = OrderStatus::label($hold['held_from'] ?? null);
        }
        $cancellation = is_array($meta['cancellation'] ?? null) ? $meta['cancellation'] : null;
        $qc = is_array($meta['quality_control'] ?? null) ? $meta['quality_control'] : null;
        if ($qc) {
            $qc['attachments'] = array_values(array_filter(array_map($file, (array) ($qc['attachments'] ?? []))));
        }

        static $shipFrom = null;
        $shipFrom ??= \App\Models\StorePickupLocation::query()->orderBy('id')->get(['name', 'address'])
            ->map(fn ($l) => trim($l->name . ($l->address ? ', ' . $l->address : '')))->filter()->values()->all()
            ?: ['Mecarvi Warehouse, 233 Stray Way Circle, Suite B, McDonough, GA 30253'];
        $address = fn ($a) => is_string($a) && str_starts_with(trim($a), '{') ? collect(json_decode($a, true) ?: [])->only(['name', 'street', 'address', 'city', 'state', 'zip', 'country'])->filter(fn ($v) => is_scalar($v) && $v !== '')->implode(', ') : trim(str_replace("\n", ', ', (string) $a));
        $shipTo = array_values(array_unique(array_filter([$address($order->shipping_address), $address($order->billing_address)])));

        return [
            'status_label' => OrderStatus::label($order->status),
            'payment_status_label' => OrderStatus::paymentLabel($order->payment_status),
            'payment_options' => array_map(fn ($v, $k) => ['value' => $k, 'label' => $v], OrderStatus::PAYMENT_LABELS, array_keys(OrderStatus::PAYMENT_LABELS)),
            'after_sales_status' => $order->after_sales_status,
            'after_sales_label' => OrderStatus::afterSalesLabel($order->after_sales_status),
            'after_sales_options' => array_map(fn ($v, $k) => ['value' => $k, 'label' => $v], OrderStatus::AFTER_SALES_LABELS, array_keys(OrderStatus::AFTER_SALES_LABELS)),
            'fulfillment_type' => $method,
            'fulfillment_type_label' => OrderStatus::methodLabel($method),
            'status_options' => self::options($order),
            'all_statuses' => self::allStatuses(),
            'status_choices' => OrderStatusChangeService::choices() + ['ship_from' => $shipFrom, 'ship_to' => $shipTo],
            'refundable_amount' => OrderStatusChangeService::refundable($order),
            'delivery_confirmation' => self::deliveryPayload($order),
            'cancellation' => $cancellation,
            'hold' => $hold,
            'quality_control' => $qc,
            'shipment' => is_array($meta['shipment'] ?? null) ? $meta['shipment'] : null,
            'tracking_history' => array_values((array) ($meta['tracking_history'] ?? [])),
            'notes_thread' => $order->notes()->whereNull('parent_id')->with('replies')->latest('id')->get()
                ->map(fn ($n) => self::notePayload($order, $n) + ['replies' => $n->replies->map(fn ($r) => self::notePayload($order, $r))->values()])->values(),
        ];
    }

    public static function notePayload(EcommerceOrder $order, \App\Models\EcommerceOrderNote $n): array
    {
        return [
            'id' => $n->id,
            'parent_id' => $n->parent_id,
            'author' => $n->author_name ?: 'Staff',
            'author_role' => $n->author_role ?: 'Staff',
            'text' => $n->body,
            'attachment' => $n->attachment_path ? ['name' => $n->attachment_name, 'size' => $n->attachment_size, 'url' => self::fileUrl($order, $n->attachment_path)] : null,
            'created_at' => optional($n->created_at)->toIso8601String(),
        ];
    }

    /** One history row for the admin screen. */
    public static function eventPayload(EcommerceOrder $order, EcommerceOrderStatusEvent $ev): array
    {
        return [
            'id' => $ev->id,
            'order_id' => $ev->order_id,
            'user_id' => $ev->user_id,
            'user_name' => $ev->actor_name ?: $ev->user?->name ?: ($ev->user_id ? null : 'System'),
            'user_role' => $ev->actor_role ?: ($ev->user_id ? null : 'System'),
            'is_internal' => (bool) $ev->is_internal,
            'status' => $ev->status,
            'status_label' => OrderStatus::label($ev->status),
            'previous_status' => $ev->previous_status,
            'previous_status_label' => $ev->previous_status ? OrderStatus::label($ev->previous_status) : null,
            'label' => $ev->label,
            'note' => $ev->note,
            'attachment' => $ev->attachment_path ? [
                'name' => $ev->attachment_name,
                // Private status files get a signed link; proof files are already public links.
                'url' => preg_match('#^(https?://|/storage/)#', $ev->attachment_path) ? $ev->attachment_path : self::fileUrl($order, $ev->attachment_path),
            ] : null,
            'created_at' => optional($ev->created_at)->toIso8601String(),
        ];
    }
}
