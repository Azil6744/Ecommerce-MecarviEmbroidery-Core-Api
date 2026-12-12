<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\SalesDocumentController;
use App\Models\EcommerceOrder;
use App\Models\SalesDocument;
use App\Support\OrderStatus;

/**
 * What can still be credited on an order (admin "Issue Credit Memo").
 * The credit can never be more than the invoice total, less what was already credited or refunded.
 */
class CreditMemoEligibilityService
{
    private const PAID = ['paid', 'partially_paid', 'refunded', 'partially_refunded'];

    public function forOrder(EcommerceOrder $order): array
    {
        $order->loadMissing(['items.product', 'transactions', 'returns']);
        $memos = SalesDocument::query()->where('type', 'credit_memo')
            ->where(fn ($q) => $q->where('order_id', $order->id)->when($order->user_id, fn ($w) => $w->orWhere('user_id', $order->user_id)))
            ->get();
        $orderMemos = $memos->where('order_id', $order->id);

        $total = round((float) $order->total_amount, 2);
        $shipping = round((float) $order->shipping_amount, 2);
        $tax = round((float) $order->tax_amount, 2);
        $itemsTotal = round((float) $order->items->sum(fn ($i) => (float) $i->unit_price * (int) $i->quantity), 2);
        $discount = min($itemsTotal, round((float) $order->discount_amount, 2)); // already includes the membership discount
        // Charges inside the order total that have no field of their own (packaging, turnaround, tip…).
        $other = round($total - ($itemsTotal - $discount + $shipping + $tax), 2);
        if ($other < 0) {
            $discount = min($itemsTotal, round($discount - $other, 2));
            $other = 0.0;
        }

        // What earlier memos took. A memo issued for less than its eligible credit only used that share of each line.
        $usedItems = [];
        $usedShipping = $usedOther = 0.0;
        foreach ($orderMemos as $memo) {
            $eligible = (float) ($memo->totals['eligible'] ?? 0);
            $share = $eligible > 0 ? min(1, (float) $memo->total / $eligible) : 1;
            $usedShipping += (float) ($memo->charges['shipping'] ?? 0) * $share;
            $usedOther += (float) ($memo->charges['other'] ?? 0) * $share;
            foreach ((array) $memo->items as $line) {
                // Memos made before order_item_id was stored are matched by product.
                $source = ! empty($line['order_item_id'])
                    ? $order->items->firstWhere('id', $line['order_item_id'])
                    : $order->items->first(fn ($i) => (int) $i->product_id === (int) ($line['product_id'] ?? 0) && $i->product_name === ($line['name'] ?? ''));
                if ($source) {
                    $usedItems[$source->id] = ($usedItems[$source->id] ?? 0) + (float) ($line['line_total'] ?? 0) * $share;
                }
            }
        }

        $credited = round((float) $orderMemos->sum('total'), 2);
        $refunded = $this->refunded($order, $total);
        $payment = strtolower((string) $order->payment_status);
        $void = OrderStatus::normalize((string) $order->status) === OrderStatus::CANCELLED && ! in_array($payment, self::PAID, true);
        $remaining = $void ? 0.0 : max(0, round($total - $credited - $refunded, 2));

        $taxable = $itemsTotal - $discount;
        [$taxTypes, $defaultTax] = $this->taxTypes($taxable > 0 ? $tax / $taxable * 100 : 0);

        return [
            'invoice_total' => $total,
            'credited' => $credited,
            'refunded' => $refunded,
            'remaining' => $remaining,
            'void' => $void,
            'discount_rate' => $itemsTotal > 0 ? round($discount / $itemsTotal, 8) : 0,
            'shipping' => max(0, round($shipping - $usedShipping, 2)),
            'other_charges' => max(0, round($other - $usedOther, 2)),
            'tax_types' => $taxTypes,
            'default_tax' => $defaultTax,
            'invoices' => $this->invoices($order, $total, $remaining, $memos),
            'items' => $order->items->map(function ($i) use ($usedItems) {
                $price = round((float) $i->unit_price, 2);
                $left = max(0, round($price * (int) $i->quantity - ($usedItems[$i->id] ?? 0), 2));

                return [
                    'id' => $i->id,
                    'product_id' => $i->product_id,
                    'name' => (string) $i->product_name,
                    'description' => trim(strip_tags((string) ($i->product?->short_description ?? ''))),
                    'image' => SalesDocumentController::itemImage($i),
                    'qty' => (int) $i->quantity,
                    'unit_price' => $price,
                    'remaining_amount' => $left,
                    'remaining_qty' => $price > 0 ? min((int) $i->quantity, (int) ceil(round($left / $price, 4))) : 0,
                ];
            })->values()->all(),
        ];
    }

    private function refunded(EcommerceOrder $order, float $total): float
    {
        if (strtolower((string) $order->payment_status) === 'refunded') {
            return $total;
        }
        $returns = (float) $order->returns->whereNotNull('refunded_at')->sum('refund_amount');
        $transactions = (float) $order->transactions->sum('refunded_amount');

        return round(min($total, max($returns, $transactions)), 2);
    }

    /** The order's own invoice first, then the customer's sales invoices that are not tied to another order. */
    private function invoices(EcommerceOrder $order, float $total, float $remaining, $memos): array
    {
        $list = [['number' => 'INV-' . $order->order_number, 'total' => $total, 'remaining' => $remaining]];
        if (! $order->user_id) {
            return $list;
        }
        $sales = SalesDocument::query()->where('type', 'invoice')->where('user_id', $order->user_id)->where('status', '!=', 'cancelled')->orderByDesc('id')->limit(100)->get();
        foreach ($sales as $doc) {
            $source = $doc->details['source_order_number'] ?? null;
            if ($source && $source !== $order->order_number) {
                continue;
            }
            $used = (float) $memos->filter(fn ($m) => ($m->details['invoice_number'] ?? null) === $doc->number)->sum('total');
            $list[] = ['number' => $doc->number, 'total' => round((float) $doc->total, 2), 'remaining' => max(0, round((float) $doc->total - $used, 2))];
        }

        return $list;
    }

    /** Tax Configuration rates plus the order's own rate when it is none of them; new items start on the rate the order was charged. */
    private function taxTypes(float $rate): array
    {
        $types = AdminFormOptions::taxTypes();
        foreach ($types as $t) {
            if (abs($t['rate'] - $rate) < 0.05) {
                return [$types, $t['value']];
            }
        }
        $shown = rtrim(rtrim(number_format($rate, 2), '0'), '.');
        $types[] = ['value' => 'order_tax', 'label' => "Order Tax ({$shown}%)", 'short' => "Order Tax {$shown}%", 'rate' => round($rate, 6)];

        return [$types, 'order_tax'];
    }
}
