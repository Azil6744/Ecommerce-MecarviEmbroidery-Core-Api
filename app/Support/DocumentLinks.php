<?php

namespace App\Support;

use App\Models\Contract;
use App\Models\SalesDocument;
use Illuminate\Support\Facades\Storage;

/** Private links and PDF copies of invoices, estimates, credit memos and contracts for customer emails. */
final class DocumentLinks
{
    /** Documents behind the buttons of the admin's test emails; no customer's document is ever used for them. */
    private const SAMPLES = [1 => 'invoice', 2 => 'estimate', 3 => 'credit_memo'];

    private const NAMES = ['invoice' => 'Invoice', 'estimate' => 'Estimate', 'credit_memo' => 'Credit Memo'];

    public static function sales(SalesDocument $d): string
    {
        return self::url('sales', $d->id);
    }

    public static function contract(Contract $c): string
    {
        return self::url('contract', $c->id);
    }

    public static function url(string $kind, int $id): string
    {
        return rtrim((string) config('app.url'), '/') . "/api/v1/public/documents/{$kind}/{$id}/" . self::token($kind, $id);
    }

    /** Nobody can guess the link of another document. */
    public static function token(string $kind, int $id): string
    {
        return substr(hash_hmac('sha256', "document|{$kind}|{$id}", (string) config('app.key')), 0, 40);
    }

    /** @return array{name: string, body: string, mime: string}|null */
    public static function file(string $kind, int $id): ?array
    {
        if ($kind === 'contract') {
            $contract = Contract::with('documents')->find($id);
            if (! $contract) {
                return null;
            }
            $file = $contract->documents->first(fn ($d) => $d->is_current && ! $d->amendment_id && Storage::disk('public')->exists($d->path));
            if ($file) {
                return ['name' => $file->name, 'body' => Storage::disk('public')->get($file->path), 'mime' => $file->mime ?: 'application/pdf'];
            }

            return ['name' => "{$contract->number}.pdf", 'body' => self::contractPdf($contract), 'mime' => 'application/pdf'];
        }
        $document = match ($kind) {
            'sales' => SalesDocument::find($id),
            'sample' => self::sample(self::SAMPLES[$id] ?? ''),
            default => null,
        };

        return $document ? ['name' => "{$document->number}.pdf", 'body' => self::salesPdf($document), 'mime' => 'application/pdf'] : null;
    }

    /** Link of the sample document that belongs to a test email, or null when the email is not about a document. */
    public static function sampleUrl(string $event): ?string
    {
        foreach (self::SAMPLES as $id => $type) {
            if (str_starts_with($event, $type . '_')) {
                return self::url('sample', $id);
            }
        }

        return null;
    }

    /** The document described by the example values of the test emails; it is never saved. */
    private static function sample(string $type): ?SalesDocument
    {
        $item = fn (string $name, $qty, $price) => ['name' => $name, 'qty' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price];
        [$number, $items, $totals, $details] = match ($type) {
            'invoice' => ['INV-2026-00846', [$item('Custom embroidered polo shirt', 20, 22.5), $item('Logo digitizing', 1, 50)], ['subtotal' => 500, 'discount' => 25, 'shipping' => 25, 'tax' => 35],
                ['invoice_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(), 'payment_terms' => 'Net 14']],
            'estimate' => ['EST-2026-00248', [$item('Custom embroidered polo shirt', 20, 20), $item('Logo digitizing', 1, 50)], ['subtotal' => 450, 'discount' => 25, 'shipping' => 25, 'tax' => 35],
                ['estimate_date' => now()->toDateString(), 'payment_due_date' => now()->addDays(14)->toDateString(), 'payment_terms' => '50% Deposit']],
            'credit_memo' => ['CM-2026-00182', [$item('Embroidery service adjustment', 1, 125)], ['subtotal' => 125],
                ['credit_date' => now()->toDateString(), 'invoice_number' => 'INV-2026-00846', 'reason' => 'Billing correction']],
            default => [null, [], [], []],
        };

        return $number ? (new SalesDocument)->forceFill([
            'id' => 0, 'type' => $type, 'number' => $number, 'status' => 'sample', 'currency' => 'USD', 'items' => $items, 'totals' => $totals, 'details' => $details,
            'total' => $totals['subtotal'] - ($totals['discount'] ?? 0) + ($totals['shipping'] ?? 0) + ($totals['tax'] ?? 0),
            'customer' => ['customer_name' => 'Marcus Thomas', 'account_number' => 'ME-2612240'],
        ]) : null;
    }

    private static function salesPdf(SalesDocument $d): string
    {
        $data = CustomerEmailTriggers::documentData($d);
        $customer = (array) $d->customer;
        $money = fn ($v) => CustomerEmailTriggers::money($v, $d->currency);
        $lines = [[config('app.name', 'Mecarvi Embroidery')], [''], ['Bill to', true]];
        foreach (array_unique(array_filter([$customer['business_name'] ?? null, $customer['customer_name'] ?? null])) as $name) {
            $lines[] = [$name];
        }
        foreach (preg_split('/\R/', (string) ($customer['address'] ?? '')) as $row) {
            $row !== '' && $lines[] = [$row];
        }
        $lines[] = [''];
        $dates = match ($d->type) {
            'invoice' => ['Invoice date' => $data['invoice_date'], 'Due date' => $data['due_date']],
            'estimate' => ['Estimate date' => $data['issue_date'], 'Valid until' => $data['expiry_date']],
            default => ['Credit date' => $data['issue_date'], 'Invoice' => $data['invoice_number'], 'Valid until' => $data['expiry_date'], 'Reason' => $data['reason']],
        };
        foreach (array_filter($dates) as $label => $value) {
            $lines[] = ["{$label}: {$value}"];
        }
        $lines[] = [''];
        $lines[] = ['Items', true];
        foreach ((array) $d->items as $item) {
            $quantity = $item['qty'] ?? 1;
            $lines[] = [($item['name'] ?? 'Item') . ": {$quantity} x " . $money($item['unit_price'] ?? 0) . ' = ' . $money($item['line_total'] ?? 0)];
        }
        $lines[] = [''];
        foreach (['item_subtotal' => 'Subtotal', 'subtotal' => 'Subtotal', 'shipping' => 'Shipping', 'extra_charges' => 'Extra charges', 'discount' => 'Discount', 'tax' => 'Tax'] as $key => $label) {
            $value = (float) (((array) $d->totals)[$key] ?? 0);
            if (abs($value) > 0) {
                $lines[] = ["{$label}: " . ($key === 'discount' ? '-' : '') . $money($value)];
            }
        }
        $lines[] = ['Total: ' . $data['amount'], true];
        if ($d->type === 'invoice') {
            $lines[] = ['Outstanding balance: ' . $data['outstanding_balance'], true];
        } elseif ($d->type === 'credit_memo') {
            $lines[] = ['Remaining balance: ' . $data['remaining_balance'], true];
        }
        foreach (preg_split('/\R/', trim(strip_tags((string) $d->terms))) as $i => $row) {
            if ($i === 0 && $row !== '') {
                array_push($lines, [''], ['Terms', true]);
            }
            $row !== '' && $lines[] = [$row];
        }

        return SimpleTextPdf::make(self::NAMES[$d->type] . ' ' . $d->number, $lines);
    }

    private static function contractPdf(Contract $c): string
    {
        $day = fn ($v) => CustomerEmailTriggers::day($v) ?: '-';
        $lines = [
            [(string) ($c->title ?: $c->contract_type), true], [''],
            ['Provider: ' . ($c->provider['company'] ?? '')],
            ['Client: ' . $c->clientName()],
            ['Contract period: ' . $day($c->start_date) . ' to ' . $day($c->end_date)],
            ['Contract value: ' . CustomerEmailTriggers::money($c->value, $c->currency)],
            ['Payment terms: ' . $c->payment_terms],
        ];
        foreach (['Description' => $c->description, 'Scope of work' => $c->scope_of_work] as $title => $text) {
            if (is_string($text) && trim(strip_tags($text)) !== '') {
                array_push($lines, [''], [$title, true]);
                foreach (preg_split('/\R/', trim(strip_tags($text))) as $row) {
                    $lines[] = [$row];
                }
            }
        }
        foreach (['provider' => 'Provider', 'client' => 'Client'] as $side => $label) {
            $s = (array) ($c->signatures[$side] ?? []);
            if (filled($s['name'] ?? null)) {
                array_push($lines, [''], ["{$label} signature: {$s['name']}" . (filled($s['date'] ?? null) ? ', ' . $day($s['date']) : '')]);
            }
        }

        return SimpleTextPdf::make("Contract {$c->number}", $lines);
    }
}
