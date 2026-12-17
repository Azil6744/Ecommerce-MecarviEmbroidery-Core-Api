<?php

namespace App\Services;

use App\Models\SalesDocument;

/**
 * What can still be credited on a sales invoice (admin "Issue Credit Memo").
 * Credit memos are for invoices only (store orders use returns / replacements), and only for
 * completed (paid) invoices. The credit can never be more than the invoice total less earlier credits.
 */
class CreditMemoEligibilityService
{
    /** Invoice statuses that count as completed. */
    public const COMPLETED = ['paid'];

    public static function isCompleted(SalesDocument $invoice): bool
    {
        return $invoice->type === 'invoice' && in_array($invoice->status, self::COMPLETED, true);
    }

    /** Credit memos already issued against this invoice. */
    public static function memosFor(SalesDocument $invoice)
    {
        return SalesDocument::query()->where('type', 'credit_memo')
            ->where(fn ($q) => $q->where('details->invoice_id', (string) $invoice->id)
                ->orWhere(fn ($w) => $w->whereNull('order_id')->where('details->invoice_number', $invoice->number)))
            ->get();
    }

    public function forInvoice(SalesDocument $invoice): array
    {
        $memos = self::memosFor($invoice);
        $lines = array_values((array) ($invoice->items ?? []));
        $totals = (array) ($invoice->totals ?? []);
        $charges = (array) ($invoice->charges ?? []);

        $total = round((float) $invoice->total, 2);
        $subtotal = round((float) ($totals['subtotal'] ?? array_sum(array_map(fn ($l) => (float) ($l['line_total'] ?? 0), $lines))), 2);
        $discount = min($subtotal, round((float) ($totals['discount'] ?? 0), 2));
        $shipping = round((float) ($totals['shipping'] ?? $charges['shipping'] ?? 0), 2);
        $other = round((float) ($totals['extra_charges'] ?? 0), 2);

        // What earlier memos took. A memo issued for less than its eligible credit only used that share of each line.
        $usedItems = [];
        $usedShipping = $usedOther = 0.0;
        foreach ($memos as $memo) {
            $eligible = (float) ($memo->totals['eligible'] ?? 0);
            $share = $eligible > 0 ? min(1, (float) $memo->total / $eligible) : 1;
            $usedShipping += (float) ($memo->charges['shipping'] ?? 0) * $share;
            $usedOther += (float) ($memo->charges['other'] ?? 0) * $share;
            foreach ((array) $memo->items as $line) {
                if (! empty($line['invoice_line'])) {
                    $usedItems[(int) $line['invoice_line']] = ($usedItems[(int) $line['invoice_line']] ?? 0) + (float) ($line['line_total'] ?? 0) * $share;
                }
            }
        }

        $credited = round((float) $memos->sum('total'), 2);
        $remaining = self::isCompleted($invoice) ? max(0, round($total - $credited, 2)) : 0.0;

        // One tax for the whole invoice, or each line's own tax (as saved with the invoice).
        $wholeTax = ($charges['tax_type'] ?? 'items') !== 'items' ? (string) $charges['tax_type'] : null;
        [$taxTypes, $defaultTax] = $this->taxTypes($lines, $charges, $wholeTax);

        return [
            'invoice_total' => $total,
            'credited' => $credited,
            'remaining' => $remaining,
            'discount_rate' => $subtotal > 0 ? round($discount / $subtotal, 8) : 0,
            'shipping' => max(0, round($shipping - $usedShipping, 2)),
            'other_charges' => max(0, round($other - $usedOther, 2)),
            'tax_types' => $taxTypes,
            'default_tax' => $defaultTax,
            'items' => array_map(function ($l, $idx) use ($usedItems, $wholeTax, $defaultTax) {
                $id = $idx + 1; // invoice lines have no id of their own: the line number is used
                $qty = (float) ($l['qty'] ?? 0);
                $price = round((float) ($l['unit_price'] ?? 0), 2);
                $left = max(0, round((float) ($l['line_total'] ?? $qty * $price) - ($usedItems[$id] ?? 0), 2));

                return [
                    'id' => $id,
                    'product_id' => $l['product_id'] ?? null,
                    'name' => (string) ($l['name'] ?? ''),
                    'description' => (string) ($l['description'] ?? ''),
                    'image' => $l['image'] ?? null,
                    'qty' => $qty,
                    'unit_price' => $price,
                    'tax_type' => $wholeTax ?? ($l['tax_type'] ?? $defaultTax),
                    'remaining_amount' => $left,
                    'remaining_qty' => $price > 0 ? (int) min(ceil($qty), ceil(round($left / $price, 4))) : 0,
                ];
            }, $lines, array_keys($lines)),
        ];
    }

    /** Tax Configuration rates plus the taxes saved on the invoice (they stay valid after a rate changed). */
    private function taxTypes(array $lines, array $charges, ?string $wholeTax): array
    {
        $saved = [];
        foreach ([...$lines, $charges] as $r) {
            if (! empty($r['tax_type']) && isset($r['tax_label'])) {
                $saved[] = ['value' => $r['tax_type'], 'label' => $r['tax_label'], 'short' => $r['tax_short'] ?? $r['tax_label'], 'rate' => (float) ($r['tax_rate'] ?? 0)];
            }
        }
        $types = collect([...$saved, ...AdminFormOptions::taxTypes(), ...AdminFormOptions::LEGACY_TAXES])->unique('value')->values()->all();
        $default = $wholeTax ?? ($lines[0]['tax_type'] ?? ($types[0]['value'] ?? 'none'));

        return [$types, $default];
    }
}
