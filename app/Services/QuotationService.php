<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Models\EcommerceOrder;
use App\Models\EcommerceQuotation;
use App\Models\StorePickupLocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What may happen to a quote, and turning an accepted quote into an order.
 * The order always costs exactly what the quote said: its shipping, tax and discount are the quote's own.
 */
class QuotationService
{
    /** Where a quote may go from its current status when the customer decides. */
    private const CUSTOMER_MOVES = [
        'accepted' => ['quoted'],
        'declined' => ['pending', 'quoted', 'revision_requested'],
        'revision_requested' => ['pending', 'quoted', 'revision_requested', 'declined', 'rejected', 'expired'],
    ];

    /** Written by the server only: never taken from a customer's request. */
    private const SERVER_META = [
        'builder_data', 'internal_notes', 'timeline', 'version', 'revision_history', 'latest_revision_request', 'revision_notes',
        'revision_reason', 'previous_price', 'last_quoted_at', 'decline_reason', 'order_id', 'order_number', 'accepted_at',
        'customer_notes', 'customerInitialsColor',
    ];

    public static function status(string $status): string
    {
        return match ($status = strtolower(trim($status))) {
            'approved' => 'accepted',
            'rejected' => 'declined',
            default => $status,
        };
    }

    public static function customerMetadata(array $metadata): array
    {
        return array_diff_key($metadata, array_flip(self::SERVER_META));
    }

    public static function isExpired(EcommerceQuotation $quote): bool
    {
        return strtolower((string) $quote->status) === 'expired'
            || ($quote->valid_until && $quote->valid_until->copy()->endOfDay()->isPast());
    }

    /** Throws when the customer may not do this with the quote now. */
    public static function assertCustomerMay(EcommerceQuotation $quote, string $status): void
    {
        $current = strtolower((string) $quote->status);
        if (in_array($current, self::CUSTOMER_MOVES[$status] ?? [], true)) {
            if ($status === 'accepted' && self::isExpired($quote)) {
                throw new OrderRuleException('This quote has expired. Request a revision and our team will send you a new price.');
            }

            return;
        }
        if ($status === 'accepted' && in_array($current, ['pending', 'revision_requested'], true)) {
            throw new OrderRuleException('This quote has not been priced yet. You can approve it once our team sends you the price.');
        }
        throw new OrderRuleException('This quote is already ' . str_replace('_', ' ', self::status($current)) . ' and cannot be changed.');
    }

    /**
     * Accept a priced quote and make its order (unpaid). Accepting twice gives the same order.
     *
     * @return array{0: EcommerceQuotation, 1: EcommerceOrder, 2: bool} the quote, its order, whether the order is new
     */
    public function accept(EcommerceQuotation $quote, ?User $customer = null, ?string $note = null): array
    {
        $result = DB::transaction(function () use ($quote, $customer, $note) {
            $quote = EcommerceQuotation::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $meta = is_array($quote->metadata) ? $quote->metadata : [];

            if (! empty($meta['order_id']) && $order = EcommerceOrder::find($meta['order_id'])) {
                return [$quote, $order, false];
            }
            if ($customer) {
                self::assertCustomerMay($quote, 'accepted');
            }
            if ((float) $quote->quote_price <= 0) {
                throw new OrderRuleException('This quote has no price yet. Send the price before it is accepted.');
            }

            $quote->user_id ??= $customer?->id;
            $order = $this->createOrder($quote, $note);

            $meta['order_id'] = $order->id;
            $meta['order_number'] = $order->order_number;
            $meta['accepted_at'] = now()->toIso8601String();
            $meta['timeline'] = array_merge($meta['timeline'] ?? [], [[
                'title' => 'Quote Accepted',
                'date' => now()->format('M d, Y h:i A'), 'at' => now()->toIso8601String(),
                'description' => ($customer ? 'You accepted the quote' : 'Quote accepted') . ' (Total: $' . number_format((float) $quote->quote_price, 2) . ')',
                'iconType' => 'accept',
            ]]);
            $quote->fill(['status' => 'accepted', 'metadata' => $meta])->save();

            return [$quote, $order, true];
        });

        [$quote, $order, $new] = $result;
        if ($new) {
            LoyaltyService::awardPendingOrderPoints($order);
            $this->notifyAccepted($quote, $order);
        }

        return $result;
    }

    private function createOrder(EcommerceQuotation $quote, ?string $note): EcommerceOrder
    {
        $quote->loadMissing(['product', 'user']);
        $custom = is_array($quote->customization) ? $quote->customization : [];
        $builder = (array) data_get($quote->metadata, 'builder_data', []);
        $sums = $this->breakdown($quote, $builder, $custom);

        $address = $builder['shippingAddress'] ?? null ?: ($custom['shipping_address'] ?? null);
        if (is_array($address)) {
            $address = array_filter($address, fn ($v) => is_scalar($v) && trim((string) $v) !== '')
                ? \App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::formatAddress($address) : null;
        }
        $pickup = str_contains(strtolower((string) ($builder['fulfillmentMethod'] ?? $custom['shipping_method'] ?? '')), 'pickup')
            || str_contains(strtolower((string) ($builder['fulfillmentMethod'] ?? '')), 'pick up');
        $store = $pickup && is_numeric($custom['pickup_store_id'] ?? null) ? StorePickupLocation::find((int) $custom['pickup_store_id']) : null;
        $delivery = null;
        try {
            $delivery = ! empty($builder['estimatedDeliveryRaw']) ? Carbon::parse($builder['estimatedDeliveryRaw'])->endOfDay() : null;
        } catch (\Throwable) {
        }

        do {
            $number = EcommerceOrder::generateOrderNumber();
        } while (EcommerceOrder::where('order_number', $number)->exists());

        $order = EcommerceOrder::create([
            'order_number' => $number,
            'user_id' => $quote->user_id,
            'customer_name' => $quote->customer_name ?: $quote->user?->name ?: 'Customer',
            'customer_email' => $quote->customer_email ?: $quote->contact_email ?: $quote->user?->email ?: throw new OrderRuleException('This quote has no email address. Add one before it is accepted.'),
            'customer_phone' => $quote->customer_phone,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'total_amount' => $sums['total'],
            'subtotal' => $sums['subtotal'],
            'shipping_amount' => $sums['shipping'],
            'discount_amount' => $sums['discount'],
            'tax_amount' => $sums['tax'],
            'shipping_address' => $pickup ? null : ($address ?: null),
            'billing_address' => is_string($builder['customerAddress'] ?? null) ? $builder['customerAddress'] : null,
            'shipping_method' => $pickup ? 'Store Pickup' : ($builder['shippingMethod'] ?? null),
            'pickup_location_id' => $store?->id,
            'notes' => trim((string) $note) !== '' ? trim((string) $note) : null,
            'order_date' => Carbon::today(),
            'estimated_delivery_at' => $delivery && $delivery->isFuture() ? $delivery : null,
            'metadata' => [
                'source' => 'quotation',
                'stock_restored' => true, // quoted goods are made to order: no stock was taken, so none goes back on cancel
                'quotation_id' => $quote->id,
                'quote_number' => $quote->quote_number,
                'quote_version' => (int) data_get($quote->metadata, 'version', 1),
                'payment_terms' => $builder['paymentTerms'] ?? null,
                'tax_rate' => $sums['tax'] > 0 ? (float) ($builder['taxRate'] ?? 0) : 0,
            ],
        ]);
        foreach ($sums['lines'] as $line) {
            $order->items()->create($line);
        }
        $order->statusEvents()->create(['user_id' => $quote->user_id, 'status' => 'pending', 'label' => 'Order placed']);
        try {
            app(OrderTransactionLedger::class)->record($order, ['shipping' => $sums['shipping']]);
        } catch (\Throwable $e) {
            Log::error('Quote order ledger failed: ' . $e->getMessage(), ['order' => $order->order_number]);
        }

        return $order;
    }

    /** The quote's own lines and amounts when they add up to its price, otherwise one line at the price. */
    private function breakdown(EcommerceQuotation $quote, array $builder, array $custom): array
    {
        $total = round((float) $quote->quote_price, 2);
        $money = fn ($v) => round((float) (is_numeric($v) ? $v : 0), 2);
        $discount = max(0, $money($builder['discountAmount'] ?? 0));
        $shipping = max(0, $money($builder['shippingFee'] ?? 0) + $money($builder['deliveryFee'] ?? 0));
        $tax = max(0, $money($builder['taxAmount'] ?? 0));
        $items = array_values(array_filter((array) ($builder['items'] ?? []), 'is_array'));

        $lines = [];
        foreach ($items as $item) {
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $unit = is_numeric($item['unitPrice'] ?? null) ? (float) $item['unitPrice'] : 0.0;
            $name = trim((string) ($item['name'] ?? '')) ?: 'Custom Embroidered Item';
            $isProduct = $quote->product && (count($items) === 1 || strcasecmp($name, (string) $quote->product->name) === 0);
            $lines[] = [
                'product_id' => $isProduct ? $quote->product_id : null,
                'product_name' => mb_substr($name, 0, 255),
                'product_sku' => $isProduct ? $quote->product->sku : null,
                'quantity' => $qty,
                'unit_price' => $unit,
                'total_price' => round($unit * $qty, 2),
                'product_options' => array_filter([
                    'quote_number' => $quote->quote_number,
                    'color' => $item['color'] ?? null,
                    'size' => $item['size'] ?? null,
                    'decoration' => $item['decoration'] ?? null,
                ], fn ($v) => is_scalar($v) && trim((string) $v) !== '' && $v !== '—'),
            ];
        }
        foreach (array_filter((array) ($builder['extraCharges'] ?? []), 'is_array') as $charge) {
            $amount = $money($charge['amount'] ?? 0);
            if ($amount < 0) {
                $discount += -$amount;
            } elseif ($amount > 0) {
                $lines[] = [
                    'product_id' => null, 'product_name' => mb_substr(trim((string) ($charge['label'] ?? '')) ?: 'Extra Charge', 0, 255), 'product_sku' => null,
                    'quantity' => 1, 'unit_price' => $amount, 'total_price' => $amount, 'product_options' => ['quote_number' => $quote->quote_number, 'type' => 'extra_charge'],
                ];
            }
        }

        $subtotal = round(array_sum(array_column($lines, 'total_price')), 2);
        $gap = round($total - ($subtotal - $discount + $shipping + $tax), 2);
        if ($items && $subtotal > 0 && $discount <= $subtotal && abs($gap) <= 0.05 && $tax + $gap >= 0) {
            // A cent of rounding goes to the tax, so the parts always add up to the agreed price.
            if ($gap != 0.0) {
                $tax > 0 ? $tax = round($tax + $gap, 2) : $subtotal = round($subtotal + $gap, 2);
            }

            return compact('total', 'subtotal', 'discount', 'shipping', 'tax', 'lines');
        }

        $qty = max(1, (int) $quote->quantity);
        $row = data_get($custom, 'matrix_rows.0', []);

        return ['total' => $total, 'subtotal' => $total, 'discount' => 0, 'shipping' => 0, 'tax' => 0, 'lines' => [[
            'product_id' => $quote->product?->id,
            'product_name' => mb_substr((string) ($quote->product?->name ?? $custom['product_name'] ?? data_get($custom, 'products.0.name') ?? "Quote #{$quote->quote_number}"), 0, 255),
            'product_sku' => $quote->product?->sku,
            'quantity' => $qty,
            'unit_price' => round($total / $qty, 2),
            'total_price' => $total,
            'product_options' => array_filter([
                'quote_number' => $quote->quote_number,
                'color' => is_array($row) ? ($row['color'] ?? null) : null,
                'embroidery_type' => $custom['embroidery_type'] ?? null,
            ], fn ($v) => is_scalar($v) && trim((string) $v) !== ''),
        ]]];
    }

    private function notifyAccepted(EcommerceQuotation $quote, EcommerceOrder $order): void
    {
        try {
            $emails = app(EmailNotificationService::class);
            if ($email = $quote->contact_email ?: $quote->customer_email ?: $quote->user?->email) {
                $emails->sendEvent('approved_qoute', [
                    'customer_name' => $quote->customer_name ?: 'Customer',
                    'customer_email' => $email,
                    'quote_number' => $quote->quote_number,
                    'total_amount' => '$' . number_format((float) $quote->quote_price, 2),
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ], $email);
            }
            $order = $order->fresh('items.product');
            $emails->sendOrderEvent('order_placed', $order);
            $emails->sendOrderEvent('new_order', $order);
        } catch (\Throwable $e) {
            Log::warning('Failed sending accepted quote emails: ' . $e->getMessage());
        }
    }
}
