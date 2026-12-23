<?php

namespace App\Services;

use App\Exceptions\ReplacementException;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceReplacement;
use App\Models\Product;
use App\Models\User;
use App\Support\ReplacementAddress;
use Illuminate\Support\Facades\DB;

class ReplacementOrderService
{
    public const HELD = 'on_hold_awaiting_return';

    /** The stages a replacement order goes through. It moves one stage at a time; quality control may send it back. */
    private const STAGES = [
        self::HELD => 0,
        'confirmed' => 1,
        'in_production' => 2,
        'production_complete' => 2,
        'processing' => 2,
        'quality_control' => 3,
        'preparing_for_shipment' => 3,
        'ready_for_pickup' => 4,
        'shipped' => 4,
        'out_for_delivery' => 4,
        'in_transit' => 4,
        'delivered' => 5,
        'completed' => 6,
    ];

    /** Set while this service itself changes an order, so the model guard does not block it. */
    private static bool $internal = false;

    /**
     * Generate a separate $0.00 replacement order linked to the original order,
     * preserving product specs, customization, artwork, and approved proofs.
     */
    public function createFromReplacement(EcommerceReplacement $replacement, ?User $actor = null): EcommerceOrder
    {
        if ($replacement->replacement_order_id) {
            $existing = EcommerceOrder::find($replacement->replacement_order_id);
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($replacement, $actor) {
            $replacement->loadMissing(['order.items', 'order.proofs', 'items.originalOrderItem', 'user']);
            $original = $replacement->order;
            $user = $replacement->user;

            $awaitingReturn = (bool) ($replacement->require_return && ! $replacement->return_received_at);
            $initialStatus = $awaitingReturn ? self::HELD : 'confirmed';
            $pickup = $replacement->fulfillment_method === 'pickup';

            $address = ReplacementAddress::normalize((array) ($replacement->shipping_address ?? []));
            if ($address['street'] === '') {
                $address = ReplacementAddress::fromOrder($original);
            }

            $order = EcommerceOrder::create([
                'order_number' => $this->generateReplacementOrderNumber($original),
                'user_id' => $replacement->user_id,
                'customer_name' => $address['name'] ?: ($original?->customer_name ?? $user?->name ?? 'Customer'),
                'customer_email' => $original?->customer_email ?? $user?->email ?? '',
                'customer_phone' => $address['phone'] ?: ($original?->customer_phone ?? $user?->phone),
                'company_name' => $original?->company_name,
                'status' => $initialStatus,
                'payment_status' => 'complimentary',
                'payment_method' => 'Complimentary Replacement',
                'order_date' => now()->toDateString(),
                'currency' => $original?->currency ?? 'USD',
                'total_amount' => 0.00,
                'subtotal' => 0.00,
                'shipping_amount' => 0.00,
                'tax_amount' => 0.00,
                'discount_amount' => 0.00,
                'membership_discount_amount' => 0.00,
                'tip_amount' => 0.00,
                'donation_amount' => 0.00,
                'loyalty_points_earned' => 0,
                'loyalty_points_redeemed' => 0,
                'shipping_address' => json_encode(array_filter($address, fn ($v) => $v !== '')),
                'billing_address' => $original?->billing_address,
                'shipping_method' => $pickup ? 'Store Pickup' : $original?->shipping_method,
                'pickup_location_id' => $pickup ? $original?->pickup_location_id : null,
                'is_replacement' => true,
                'parent_order_id' => $original?->id,
                'replacement_request_id' => $replacement->id,
                'order_type' => 'replacement',
                'metadata' => [
                    'replacement_request_number' => $replacement->request_number,
                    'original_order_number' => $original?->order_number ?? $replacement->order_number,
                    'shipping_cost_responsibility' => $replacement->shipping_cost_responsibility,
                    'awaiting_original_return' => $awaitingReturn,
                ],
            ]);

            $shortage = false;
            foreach ($replacement->items as $repItem) {
                $qty = (int) $repItem->approved_qty;
                if ($qty <= 0) {
                    continue;
                }

                // The product and specifications recorded on the request (the purchased item unless the customer chose another).
                $origItem = $repItem->originalOrderItem;
                $productId = $repItem->replacement_product_id ?: ($origItem ? $origItem->product_id : $repItem->product_id);
                EcommerceOrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $productId,
                    'product_name' => $repItem->replacement_product_name ?: ($origItem?->product_name ?? $repItem->product_name),
                    'product_sku' => $repItem->replacement_sku ?: ($origItem?->product_sku ?? $repItem->sku),
                    'quantity' => $qty,
                    'unit_price' => 0.00,
                    'total_price' => 0.00,
                    'product_options' => array_merge(
                        (array) ($repItem->replacement_specs ?? $origItem?->product_options ?? $repItem->specifications ?? []),
                        ['is_replacement_item' => true, 'original_order_item_id' => $repItem->original_order_item_id]
                    ),
                ]);
                $shortage = ! $this->takeStock($productId, $qty) || $shortage;
            }

            if ($shortage) {
                // Not everything was taken from stock, so a later cancellation must not put it all back.
                $order->update(['metadata' => array_merge((array) $order->metadata, ['stock_restored' => true, 'stock_shortage' => true])]);
            }

            $this->copyApprovedProofs($original, $order);
            $replacement->update(['replacement_order_id' => $order->id]);

            $order->recordStatusEvent(
                $initialStatus,
                $awaitingReturn ? 'Replacement Order Created (Awaiting Return)' : 'Replacement Order Sent to Production',
                "Generated from replacement request {$replacement->request_number}",
                $actor?->id
            );
            $replacement->recordAudit('order_generated', null, [
                'replacement_order_id' => $order->id,
                'replacement_order_number' => $order->order_number,
                'initial_status' => $initialStatus,
            ], $actor);

            return $order;
        });
    }

    /** Release an on-hold replacement order into production after the original merchandise is returned. */
    public function releaseForProduction(EcommerceReplacement $replacement, ?User $actor = null): void
    {
        $order = $replacement->replacement_order_id ? EcommerceOrder::find($replacement->replacement_order_id) : null;
        if (! $order || $order->status !== self::HELD) {
            return;
        }

        $this->internally(fn () => $order->update([
            'status' => 'confirmed',
            'metadata' => array_merge((array) $order->metadata, ['awaiting_original_return' => false]),
        ]));
        $order->recordStatusEvent(
            'confirmed',
            'Returned Item Received — Released to Production',
            "Original merchandise received for {$replacement->request_number}",
            $actor?->id
        );
    }

    /** Cancel the replacement order of a request that expired or whose approval was withdrawn. */
    public function cancel(EcommerceReplacement $replacement, string $why, ?User $actor = null): void
    {
        $order = $replacement->replacement_order_id ? EcommerceOrder::find($replacement->replacement_order_id) : null;
        if (! $order || $order->status === 'cancelled') {
            return;
        }
        if (self::stageOf($order->status) >= 4) {
            throw new ReplacementException('The replacement has already left production and can no longer be cancelled.');
        }

        $this->internally(function () use ($order) {
            $meta = (array) $order->metadata;
            if (empty($meta['stock_restored'])) {
                foreach ($order->items()->get() as $item) {
                    $this->changeStock($item->product_id, (int) $item->quantity);
                }
                $meta['stock_restored'] = true;
            }
            $order->update(['status' => 'cancelled', 'metadata' => $meta]);
        });
        $order->recordStatusEvent('cancelled', 'Replacement Order Cancelled', $why, $actor?->id);
    }

    /** Throws when a replacement order would skip a stage. */
    public function assertTransition(EcommerceOrder $order, string $from, string $to): void
    {
        $from = strtolower($from);
        $to = strtolower($to);
        if ($from === $to) {
            return;
        }
        if ($from === self::HELD) {
            throw new ReplacementException('This replacement order is on hold until the original merchandise is received. Confirm the return on the replacement request first.');
        }
        if (in_array($from, ['cancelled', 'refunded', 'voided', 'void'], true)) {
            throw new ReplacementException('This replacement order is closed.');
        }
        $toStage = self::stageOf($to);
        if ($toStage < 1) {
            throw new ReplacementException('A replacement order cannot be set to "' . str_replace('_', ' ', $to) . '" here. Use the replacement request instead.');
        }
        // An unlisted stage can only come from an order made before this workflow; it starts at the beginning.
        $fromStage = max(1, self::stageOf($from));

        $rework = $fromStage === 3 && $toStage === 2;
        $finish = $fromStage === 4 && $toStage === 6;
        if (! $rework && ! $finish && $toStage !== $fromStage && $toStage !== $fromStage + 1) {
            throw new ReplacementException('A replacement order must go through production, quality control and then shipping or pickup. It is currently "' . str_replace('_', ' ', $from) . '".');
        }

        if ($toStage === 4) {
            $request = $order->replacementRequest;
            if ($request?->shipping_fee_status === 'due') {
                throw new ReplacementException('The customer still owes the replacement shipping fee. Record the payment or waive it first.');
            }
            $pickup = $request?->fulfillment_method === 'pickup';
            if ($pickup !== ($to === 'ready_for_pickup')) {
                throw new ReplacementException($pickup ? 'This replacement is for pickup. Mark it ready for pickup.' : 'This replacement is to be shipped.');
            }
        }
    }

    /** An order with an approved replacement cannot be refunded or cancelled as a whole: the customer would be compensated twice. */
    public static function assertOriginalMayClose(EcommerceOrder $order, string $status, string $paymentStatus): void
    {
        if ($order->is_replacement) {
            return;
        }
        $closed = ['cancelled', 'canceled', 'refunded', 'voided', 'void'];
        $changes = (in_array(strtolower($status), $closed, true) && strtolower($status) !== strtolower((string) $order->getOriginal('status')))
            || (in_array(strtolower($paymentStatus), ['refunded', 'voided'], true) && strtolower($paymentStatus) !== strtolower((string) $order->getOriginal('payment_status')));
        if ($changes && ReplacementEligibilityService::hasApprovedReplacement($order->id)) {
            throw new ReplacementException('This order has an approved replacement, so it cannot be refunded or cancelled as a whole. Withdraw the replacement first, or refund the other items through Refund Requests.');
        }
    }

    /** Called from the order model before it is saved. */
    public static function guardUpdate(EcommerceOrder $order): void
    {
        if (self::$internal) {
            return;
        }
        if ($order->isDirty('status')) {
            app(self::class)->assertTransition($order, (string) $order->getOriginal('status'), (string) $order->status);
        }
        foreach (['total_amount', 'subtotal', 'shipping_amount', 'tax_amount'] as $money) {
            if ($order->isDirty($money) && (float) $order->{$money} > 0) {
                throw new ReplacementException('A complimentary replacement order must keep a zero balance.');
            }
        }
        if ($order->isDirty('payment_status')) {
            throw new ReplacementException('The payment status of a complimentary replacement order cannot be changed.');
        }
    }

    /** Called from the order model after it is saved: the request follows its order. */
    public static function syncRequest(EcommerceOrder $order): void
    {
        $status = strtolower((string) $order->status);
        $request = $order->wasChanged('status') ? $order->replacementRequest()->first() : null;
        if (self::$internal || ! $request || ! in_array($request->status, EcommerceReplacement::IN_PROGRESS_STATUSES, true)) {
            return;
        }
        $notify = app(ReplacementNotificationService::class);

        if (in_array($status, ['delivered', 'picked_up', 'completed'], true)) {
            $old = $request->status;
            $request->update(['status' => EcommerceReplacement::STATUS_COMPLETED, 'completed_at' => now()]);
            $request->recordAudit('completed', ['status' => $old], ['status' => $request->status, 'order_status' => $status]);
            $pickup = (bool) $order->pickup_location_id;
            $notify->notifyCustomer($request, $pickup ? 'picked_up' : 'delivered', "Replacement {$request->request_number} Completed",
                $pickup ? 'Your replacement was picked up. Your order replacement has been completed.' : 'Your replacement was delivered. Your order replacement has been completed.');

            return;
        }

        if ($status === 'shipped' && ! $request->shipped_at) {
            $request->update([
                'shipped_at' => now(),
                'replacement_tracking_carrier' => $order->tracking_carrier,
                'replacement_tracking_number' => $order->tracking_number,
            ]);
        }
        $request->recordAudit('order_status_changed', ['order_status' => $order->getOriginal('status')], ['order_status' => $status]);

        [$title, $body] = match ($status) {
            'in_production', 'processing' => ['In Production', 'Your replacement is now in production.'],
            'quality_control' => ['In Quality Control', 'Your replacement is being checked by our quality team.'],
            'ready_for_pickup' => ['Ready for Pickup', 'Your replacement is ready to be collected.'],
            'shipped' => ['Shipped', 'Your replacement has shipped' . ($order->tracking_number ? " via {$order->tracking_carrier} (Tracking: {$order->tracking_number})." : '.')],
            'out_for_delivery' => ['Out for Delivery', 'Your replacement is out for delivery.'],
            default => [null, null],
        };
        if ($title) {
            $notify->notifyCustomer($request, $status, "Replacement {$request->request_number} {$title}", $body);
        }
    }

    public static function stageOf(?string $status): int
    {
        return self::STAGES[strtolower((string) $status)] ?? -1;
    }

    private function internally(callable $work): void
    {
        self::$internal = true;
        try {
            $work();
        } finally {
            self::$internal = false;
        }
    }

    private function copyApprovedProofs(?EcommerceOrder $original, EcommerceOrder $order): void
    {
        foreach ($original ? $original->proofs()->where('status', 'approved')->get() : [] as $proof) {
            EcommerceOrderProof::create([
                'order_id' => $order->id,
                'proof_type' => $proof->proof_type,
                'title' => $proof->title,
                'file_path' => $proof->file_path,
                'preview_file_path' => $proof->preview_file_path,
                'status' => 'approved',
                'approved_at' => $proof->approved_at ?: now(),
                'reviewed_at' => $proof->reviewed_at ?: now(),
                'metadata' => array_merge((array) ($proof->metadata ?? []), [
                    'copied_from_order_id' => $original->id,
                    'copied_from_proof_id' => $proof->id,
                ]),
            ]);
        }
    }

    /** Takes the quantity from stock. False when there was not enough (the rest is produced or reordered). */
    private function takeStock(?int $productId, int $qty): bool
    {
        $product = $productId ? Product::lockForUpdate()->find($productId) : null;
        if (! $product || $product->stock_quantity === null || $product->is_digital) {
            return true;
        }
        $taken = min($qty, max(0, (int) $product->stock_quantity));
        $this->changeStock($productId, -$taken);

        return $taken === $qty;
    }

    private function changeStock(?int $productId, int $delta): void
    {
        $product = $productId ? Product::find($productId) : null;
        if ($delta === 0 || ! $product || $product->is_digital || $product->stock_quantity === null || strtolower((string) $product->product_type) === 'quotation') {
            return;
        }
        $stock = max(0, (int) $product->stock_quantity + $delta);
        $attrs = is_array($product->attributes) ? $product->attributes : [];
        if (array_key_exists('stockQuantity', $attrs)) {
            $attrs['stockQuantity'] = (string) $stock;
        }
        $product->forceFill(['stock_quantity' => $stock, 'attributes' => $attrs])->save();
    }

    private function generateReplacementOrderNumber(?EcommerceOrder $original): string
    {
        $base = $original?->order_number
            ? preg_replace('/-R\d+$/', '', $original->order_number)
            : 'RO-' . now()->format('Y') . '-' . random_int(100000, 999999);
        $n = 1;
        while (EcommerceOrder::where('order_number', "{$base}-R{$n}")->exists()) {
            $n++;
        }

        return "{$base}-R{$n}";
    }
}
