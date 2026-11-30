<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceReplacement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReplacementOrderService
{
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
            $initialStatus = $awaitingReturn ? 'on_hold_awaiting_return' : 'processing';

            $shipping = is_array($replacement->shipping_address) ? $replacement->shipping_address : [];
            $orderColumns = Schema::getColumnListing('ecommerce_orders');

            $orderData = [
                'order_number' => $this->generateReplacementOrderNumber(),
                'user_id' => $replacement->user_id,
                'customer_name' => $shipping['name'] ?? $original?->customer_name ?? $user?->name ?? 'Customer',
                'customer_email' => $original?->customer_email ?? $user?->email ?? '',
                'status' => $initialStatus,
                'total_amount' => 0.00,
                'order_date' => now()->toDateString(),
            ];

            $optionalFields = [
                'order_status' => $initialStatus,
                'payment_status' => 'complimentary',
                'payment_method' => 'Complimentary Replacement',
                'subtotal' => 0.00,
                'shipping_amount' => 0.00,
                'tax_amount' => 0.00,
                'discount_amount' => 0.00,
                'membership_discount_amount' => 0.00,
                'tip_amount' => 0.00,
                'donation_amount' => 0.00,
                'loyalty_points_earned' => 0,
                'loyalty_points_redeemed' => 0,
                'currency' => $original?->currency ?? 'USD',
                'customer_phone' => $shipping['phone'] ?? $original?->customer_phone ?? $user?->phone,
                'shipping_address' => $shipping['street'] ?? $shipping['address'] ?? $original?->shipping_address,
                'shipping_city' => $shipping['city'] ?? $original?->shipping_city,
                'shipping_state' => $shipping['state'] ?? $original?->shipping_state,
                'shipping_zip' => $shipping['zip'] ?? $original?->shipping_zip,
                'shipping_country' => $shipping['country'] ?? $original?->shipping_country,
                'is_replacement' => true,
                'parent_order_id' => $original?->id,
                'replacement_request_id' => $replacement->id,
                'order_type' => 'replacement',
                'metadata' => [
                    'replacement_request_number' => $replacement->request_number,
                    'original_order_number' => $original?->order_number ?? $replacement->order_number,
                    'replacement_type' => $replacement->replacement_type,
                    'shipping_cost_responsibility' => $replacement->shipping_cost_responsibility,
                    'awaiting_original_return' => $awaitingReturn,
                ],
            ];

            foreach ($optionalFields as $col => $val) {
                if (in_array($col, $orderColumns, true)) {
                    $orderData[$col] = $val;
                }
            }

            $replacementOrder = EcommerceOrder::create($orderData);

            // Create replacement order items for approved quantities at $0.00 payable
            foreach ($replacement->items as $repItem) {
                $qty = (int) ($repItem->approved_qty ?: $repItem->requested_qty);
                if ($qty <= 0) {
                    continue;
                }

                $origItem = $repItem->originalOrderItem;
                $mergedOptions = array_merge(
                    (array) ($origItem?->product_options ?? []),
                    (array) ($repItem->specifications ?? []),
                    (array) ($repItem->replacement_specs ?? []),
                    [
                        'is_replacement_item' => true,
                        'original_order_item_id' => $repItem->original_order_item_id,
                    ]
                );

                EcommerceOrderItem::create([
                    'order_id' => $replacementOrder->id,
                    'product_id' => $repItem->replacement_product_id ?: $repItem->product_id ?: $origItem?->product_id,
                    'product_name' => $repItem->replacement_product_name ?: $repItem->product_name,
                    'product_sku' => $repItem->replacement_sku ?: $repItem->sku,
                    'quantity' => $qty,
                    'unit_price' => 0.00,
                    'total_price' => 0.00,
                    'product_options' => $mergedOptions,
                ]);
            }

            // Retain approved proofs / artwork from original order
            if ($original && Schema::hasTable('ecommerce_order_proofs')) {
                $approvedProofs = $original->proofs()->where('status', 'approved')->get();
                foreach ($approvedProofs as $proof) {
                    EcommerceOrderProof::create([
                        'order_id' => $replacementOrder->id,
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

            $replacement->update(['replacement_order_id' => $replacementOrder->id]);

            if (Schema::hasTable('ecommerce_order_status_events')) {
                $replacementOrder->recordStatusEvent(
                    $initialStatus,
                    $awaitingReturn ? 'Replacement Order Created (Awaiting Return)' : 'Replacement Order Sent to Production',
                    "Generated from replacement request {$replacement->request_number}",
                    $actor?->id
                );
            }

            $replacement->recordAudit('order_generated', null, [
                'replacement_order_id' => $replacementOrder->id,
                'replacement_order_number' => $replacementOrder->order_number,
                'initial_status' => $initialStatus,
            ], $actor);

            return $replacementOrder;
        });
    }

    /**
     * Release an on-hold replacement order into production after original merchandise is returned.
     */
    public function releaseForProduction(EcommerceReplacement $replacement, ?User $actor = null): void
    {
        if (! $replacement->replacement_order_id) {
            return;
        }

        $order = EcommerceOrder::find($replacement->replacement_order_id);
        if (! $order) {
            return;
        }

        $updates = ['status' => 'processing'];
        if (Schema::hasColumn('ecommerce_orders', 'order_status')) {
            $updates['order_status'] = 'in_production';
        }
        $order->update($updates);

        if (Schema::hasTable('ecommerce_order_status_events')) {
            $order->recordStatusEvent(
                'in_production',
                'Returned Item Received — Released to Production',
                "Original merchandise received for {$replacement->request_number}",
                $actor?->id
            );
        }
    }

    private function generateReplacementOrderNumber(): string
    {
        do {
            $num = 'RO-' . now()->format('Y') . '-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        } while (EcommerceOrder::where('order_number', $num)->exists());

        return $num;
    }
}
