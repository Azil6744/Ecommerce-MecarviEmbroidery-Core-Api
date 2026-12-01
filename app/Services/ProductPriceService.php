<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Models\EcommerceCoupon;
use App\Models\GlobalAttribute;
use App\Models\Product;

/**
 * What a product line costs, worked out from the product itself and the options picked.
 * Mirrors the storefront's product pages (PhysicalProductDetail, DigitalProductWizard, DealBundleBuilder);
 * prices sent by the browser are never used.
 */
class ProductPriceService
{
    /** The storefront's own lists, used for products that have none of their own. */
    private const DEFAULTS = [
        'fabricMaterial' => ['100% Ring-Spun Cotton' => 0, 'Cotton / Polyester Blend (60/40)' => 0, 'Polyester Performance Dri-Fit' => 2, 'Heavyweight Cotton Fleece' => 4, 'Denim / Twill Canvas' => 3],
        'threadType' => ['Standard Polyester Thread' => 0, 'High-Sheen Rayon Thread' => 0.5, 'Metallic Gold Thread' => 1.5, 'Metallic Silver Thread' => 1.5, 'Glow in the Dark Thread' => 2.5],
        'digitizingInstructions' => ['Standard Logo Digitizing (Included)' => 0, 'Complex Logo Digitizing (>15k Stitches)' => 15, 'Rush 12hr Digitizing Service' => 20, 'Vector Artwork Redraw / Cleanup' => 25],
        'embroideryType' => [],
        'placement' => [],
        'sizeStep' => ['Standard (3.5" x 2")' => 0, 'Square (2.5" x 2.5")' => 5, 'Rounded Corner (3.5" x 2")' => 5, 'Mini (3.0" x 1.0")' => 5],
        'orientationStep' => ['Landscape' => 0, 'Portrait' => 0],
        'designSidesStep' => ['Front Only' => 0, 'Front & Back' => 5],
        'sourceFileStep' => ['DST' => 0, 'PES' => 0, 'EMB' => 5, 'EXP' => 0, 'JEF' => 0, 'PDF' => 0],
        'turnaroundStep' => ['Standard Delivery (24 Hours)' => 0, 'Rush Express (12 Hours)' => 10, 'Urgent Same-Day (4 - 6 Hours)' => 20],
    ];

    /** Option key in the cart => [step in the product's setup, several picks allowed by default]. */
    private const PHYSICAL = [
        'fabric_material' => ['fabricMaterial', true],
        'thread_type' => ['threadType', true],
        'digitizing_option' => ['digitizingInstructions', false],
        'embroidery_type' => ['embroideryType', false],
        'placement' => ['placement', false],
    ];

    private ?array $globalModes = null;

    /** [unit price, line total]; the total is what counts. */
    public function line(Product $product, int $quantity, array $options): array
    {
        $total = $this->total($product, $quantity, $options);

        return [round($total / max(1, $quantity), 4), $total];
    }

    public function total(Product $product, int $quantity, array $options): float
    {
        $quantity = max(1, $quantity);
        $setup = $this->setup($product);

        $deal = is_array($options['deal_bundle'] ?? null) ? $options['deal_bundle'] : null;
        if ($deal && isset($deal['positions'])) {
            return $this->dealLine($product, $quantity, $deal);
        }
        if ($product->is_digital || strtolower((string) $product->product_type) === 'digital') {
            return round(($this->base($product) + $this->digitalExtras($setup, $options)) * $quantity, 2);
        }

        $perItem = 0.0;
        $perOrder = 0.0;
        foreach (self::PHYSICAL as $key => [$step, $alwaysSeveral]) {
            $several = $alwaysSeveral || ($this->step($setup, $step)['selectionMode'] ?? null) === 'multiple';
            [$item, $order] = $this->extras($this->choices($setup, $step), $options[$key] ?? null, $several, $step);
            $perItem += $item;
            $perOrder += $order;
        }
        foreach ((array) ($options['custom_selections'] ?? []) as $id => $value) {
            if (! is_string($value) || trim($value) === '') {
                continue;
            }
            $attribute = collect((array) ($setup['customAttributes'] ?? []))
                ->first(fn ($a) => is_array($a) && ($a['enabled'] ?? true) !== false && (string) ($a['id'] ?? '') === (string) $id);
            if (! $attribute) {
                $this->notOffered($value);
            }
            [$item, $order] = $this->extras($this->activeChoices($attribute), $value, true, 'customAttributes');
            $perItem += $item;
            $perOrder += $order;
        }

        return round(max(0, $this->tiered($product, $setup, $quantity) + $perItem) * $quantity + $perOrder, 2);
    }

    public function base(Product $product): float
    {
        $price = (float) ($product->price ?? 0);
        $sale = (float) ($product->sale_price ?? 0);

        return round($sale > 0 && ($price <= 0 || $sale < $price) ? $sale : $price, 2);
    }

    public function setup(Product $product): array
    {
        $attributes = $product->getAttribute('attributes');
        if (is_string($attributes)) {
            $attributes = json_decode($attributes, true);
        }

        return is_array($attributes) ? $attributes : [];
    }

    private function step(array $setup, string $step): array
    {
        return is_array($setup[$step] ?? null) ? $setup[$step] : [];
    }

    private function tiered(Product $product, array $setup, int $quantity): float
    {
        $base = $this->base($product);
        $active = null;
        $highest = null;
        $top = -1;
        foreach ((array) ($setup['quantityPricing'] ?? $setup['quantity_pricing'] ?? []) as $tier) {
            if (! is_array($tier) || empty($tier['range']) || trim((string) ($tier['price'] ?? '')) === '') {
                continue;
            }
            [$min, $max] = $this->range((string) $tier['range']);
            if ($quantity >= $min && $quantity <= $max) {
                $active = $tier;
                break;
            }
            $upper = $max === PHP_INT_MAX ? $min : $max;
            if ($upper > $top) {
                $top = $upper;
                $highest = [$tier, $min];
            }
        }
        if (! $active && $highest && $quantity >= $highest[1]) {
            $active = $highest[0];
        }
        $price = $active ? $this->number($active['price']) : 0.0;

        return $price > 0 ? ($base > 0 ? min($base, $price) : $price) : $base;
    }

    private function range(string $range): array
    {
        if (preg_match('/(\d+)\s*[-–to]+\s*(\d+)/iu', $range, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/(\d+)\s*\+/', $range, $m)) {
            return [(int) $m[1], PHP_INT_MAX];
        }

        return preg_match('/(\d+)/', $range, $m) ? [(int) $m[1], (int) $m[1]] : [1, PHP_INT_MAX];
    }

    /** name => [price, whole order?]; null when the product does not offer this step. */
    private function choices(array $setup, string $step): ?array
    {
        $config = $this->step($setup, $step);
        if (($config['enabled'] ?? true) === false) {
            return null;
        }
        if (! empty($config['options']) && is_array($config['options'])) {
            return $this->activeChoices($config) ?: null;
        }

        return array_map(fn ($price) => [(float) $price, false], self::DEFAULTS[$step]);
    }

    private function activeChoices(array $config): array
    {
        $out = [];
        foreach ((array) ($config['options'] ?? []) as $option) {
            if (! is_array($option) || ($option['checked'] ?? true) === false || trim((string) ($option['name'] ?? '')) === '') {
                continue;
            }
            $mode = ($option['pricingMode'] ?? '') ?: ($option['pricing_mode'] ?? '') ?: $this->globalMode((string) $option['name']);
            $out[(string) $option['name']] ??= [$this->number($option['price'] ?? 0), preg_replace('/[^a-z]/', '', strtolower((string) $mode)) === 'wholeorder'];
        }

        return $out;
    }

    /** [per item, per order] price of what was picked. */
    private function extras(?array $choices, mixed $picked, bool $several, string $step): array
    {
        $sum = [0.0, 0.0];
        if ($choices === null || ! is_string($picked) || trim($picked) === '') {
            return $sum;
        }
        $names = $several && ! isset($choices[$picked]) ? array_filter(array_map('trim', explode(', ', $picked))) : [$picked];
        foreach ($names as $name) {
            if (isset($choices[$name])) {
                $sum[$choices[$name][1] ? 1 : 0] += $choices[$name][0];
            } elseif ($choices && ! ($step === 'placement' && $name === 'Custom Location')) {
                // A made-up name must not avoid the price of the real option.
                $this->notOffered($name);
            }
        }

        return $sum;
    }

    private function digitalExtras(array $setup, array $options): float
    {
        $text = fn (string $key) => trim((string) (is_scalar($options[$key] ?? null) ? $options[$key] : ''));
        $sum = 0.0;
        foreach (['size' => 'sizeStep', 'orientation' => 'orientationStep', 'design_sides' => 'designSidesStep', 'turnaround_time' => 'turnaroundStep'] as $key => $step) {
            $value = $text($key);
            if ($value !== '' && ! ($step === 'sizeStep' && str_starts_with($value, 'Custom'))) {
                $sum += $this->digitalPrice($setup, $step, $value);
            }
        }
        foreach (array_filter(array_map('trim', explode(', ', $text('source_file_formats')))) as $format) {
            $sum += $this->digitalPrice($setup, 'sourceFileStep', $format);
        }

        return $sum;
    }

    private function digitalPrice(array $setup, string $step, string $value): float
    {
        $prices = [];
        foreach ((array) ($this->step($setup, $step)['options'] ?? []) as $option) {
            if (is_array($option) && ($option['checked'] ?? true) !== false) {
                $prices[$this->digitalLabel($step, trim((string) ($option['name'] ?? '')), (string) ($option['subtext'] ?? ''))] ??= $this->number($option['price'] ?? 0);
            }
        }
        $tidy = fn ($label) => strtolower(preg_replace('/\s+/', ' ', trim((string) $label)));
        foreach ($prices ?: self::DEFAULTS[$step] as $label => $price) {
            if ($tidy($label) === $tidy($value)) {
                return (float) $price;
            }
        }
        $this->notOffered($value);
    }

    /** The label the product page stores for an option. */
    private function digitalLabel(string $step, string $name, string $subtext): string
    {
        if ($step === 'sizeStep') {
            [$title, $dims] = [$name, $subtext];
            if (str_contains($name, ' - ')) {
                [$title, $dims] = explode(' - ', $name, 2);
            } elseif (preg_match('/^(.*?)\s*\((.*?)\)$/', $name, $m)) {
                [$title, $dims] = [$m[1], $m[2]];
            }

            return "{$title} (" . ($dims !== '' ? $dims : $name) . ')';
        }
        if ($step === 'sourceFileStep') {
            $code = strtoupper(trim(str_contains($name, ' (') ? explode(' (', $name)[0] : (str_contains($name, ' - ') ? explode(' - ', $name)[0] : $name)));

            return strlen($code) > 12 ? explode(' ', $code)[0] : $code;
        }
        if ($step === 'turnaroundStep') {
            $parts = explode(' (', $name);

            return count($parts) > 1 ? trim($parts[0]) . ' (' . trim(preg_replace('/\)$/', '', $parts[1])) . ')' : trim($name . ' ' . $subtext);
        }

        return $name;
    }

    /** A line made by the deal's bundle builder: the product's price plus the logo positions picked. */
    private function dealLine(Product $product, int $quantity, array $tag): float
    {
        $deal = is_string($tag['deal_code'] ?? null) && $tag['deal_code'] !== ''
            ? EcommerceCoupon::whereRaw('UPPER(code) = ?', [strtoupper($tag['deal_code'])])->first()
            : null;
        if (! $deal || ! $deal->isDeal()) {
            throw new OrderRuleException('A deal in your cart is no longer available. Please remove it and add the product again.');
        }
        $style = is_string($tag['style'] ?? null) ? $tag['style'] : null;
        $upcharge = DealPricingService::upchargeFor((array) $deal->metadata, (int) $product->id, $style, array_filter((array) $tag['positions'], 'is_string'));

        return round(round($product->effectiveUnitPrice() + $upcharge, 2) * $quantity, 2);
    }

    private function globalMode(string $option): string
    {
        $this->globalModes ??= GlobalAttribute::with('values')->get()->flatMap(fn ($a) => $a->values)
            ->mapWithKeys(fn ($v) => [$this->key((string) $v->name) => (string) $v->pricing_mode])->all();

        return $this->globalModes[$this->key($option)] ?? 'per_item';
    }

    private function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }

    private function number(mixed $value): float
    {
        return max(0.0, (float) (is_numeric($value) ? $value : preg_replace('/[^0-9.]/', '', (string) (is_scalar($value) ? $value : 0))));
    }

    private function notOffered(string $name): never
    {
        throw new OrderRuleException('"' . mb_substr($name, 0, 80) . '" is no longer offered for a product in your cart. Please remove that product and add it again.');
    }
}
