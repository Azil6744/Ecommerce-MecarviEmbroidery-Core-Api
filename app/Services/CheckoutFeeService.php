<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Http\Controllers\Api\Admin\EcommerceConfigController;
use App\Models\DeliveryTime;
use App\Models\ShippingMethod;
use App\Models\SiteSetting;
use App\Models\StorePickupLocation;

/**
 * Packaging, turnaround and delivery fees of an order, worked out from the admin's own settings.
 * Mirrors the storefront checkout (CheckoutContext); fees sent by the browser are never used.
 */
class CheckoutFeeService
{
    private const STATES = ['california' => [36.1162, -119.6815], 'georgia' => [33.0406, -83.6430], 'nevada' => [38.3135, -117.0553], 'florida' => [27.7662, -81.6867], 'new york' => [42.1657, -74.9480], 'texas' => [31.0544, -97.5634], 'illinois' => [40.3494, -88.9861], 'washington' => [47.4009, -121.4904]];

    private const ZIP_STATES = [[90000, 96199, 'california'], [30000, 31999, 'georgia'], [88900, 89899, 'nevada'], [32000, 34999, 'florida'], [10000, 14999, 'new york'], [75000, 79999, 'texas'], [60000, 62999, 'illinois'], [98000, 99499, 'washington']];

    private const STATE_CODES = ['ca' => 'california', 'ga' => 'georgia', 'nv' => 'nevada', 'fl' => 'florida', 'ny' => 'new york', 'tx' => 'texas', 'il' => 'illinois', 'wa' => 'washington'];

    // ── Packaging ───────────────────────────────────────────────────────────

    public function packaging(array $input): float
    {
        $config = $this->config('getPackaging');
        $styles = $this->active($config['styles'] ?? []);
        $extras = $this->active($config['additional_options'] ?? []);

        $style = is_string($input['packaging_style'] ?? null) ? $input['packaging_style'] : (string) ($input['packaging_option'] ?? '');
        $packages = array_filter((array) ($input['packages'] ?? []), 'is_array');
        $chosen = ($input['packaging_mode'] ?? 'together') === 'organize' && $packages
            ? array_map(fn ($p) => is_string($p['style'] ?? null) && $p['style'] !== '' ? $p['style'] : ($style ?: 'standard'), $packages)
            : [$style];

        $sum = 0.0;
        foreach ($chosen as $name) {
            $sum += $this->stylePrice($styles, trim($name));
        }
        foreach ((array) ($input['additional_packaging_options'] ?? []) as $id) {
            $option = $this->extra($extras, $id);
            if (! $option) {
                throw new OrderRuleException('A packaging option you picked is no longer available. Please choose your packaging again.');
            }
            $sum += $this->number($option['price'] ?? 0);
        }

        return round($sum, 2);
    }

    /** Names of the paid packaging extras that were really picked. */
    public function packagingExtras(array $input): array
    {
        $extras = $this->active($this->config('getPackaging')['additional_options'] ?? []);

        return array_values(array_filter(array_map(fn ($id) => strtolower((string) ($this->extra($extras, $id)['name'] ?? '')), (array) ($input['additional_packaging_options'] ?? []))));
    }

    private function stylePrice(array $styles, string $wanted): float
    {
        if ($wanted === '') {
            return 0.0;
        }
        foreach ($styles as $style) {
            $label = strtolower((string) (($style['name'] ?? '') ?: ($style['id'] ?? '')));
            if (str_contains($label, strtolower($wanted)) || (string) ($style['id'] ?? '') === $wanted) {
                return ! empty($style['includedInPrice']) ? 0.0 : $this->number($style['price'] ?? 0);
            }
        }
        $wanted = strtolower($wanted);

        return str_contains($wanted, 'premium') ? 7.99 : (str_contains($wanted, 'luxury') ? 14.99 : 0.0);
    }

    private function extra(array $extras, mixed $id): ?array
    {
        $id = strtolower(trim((string) (is_scalar($id) ? $id : '')));
        foreach ($extras as $option) {
            if ((string) ($option['id'] ?? '') === $id || strtolower((string) ($option['name'] ?? '')) === $id) {
                return $option;
            }
        }

        return null;
    }

    // ── Turnaround ──────────────────────────────────────────────────────────

    /**
     * @param array $setups the products' own setup (attributes), one per order line
     * @return array{fee: float, name: ?string} charged once per order
     */
    public function turnaround(array $setups, mixed $id, mixed $name): array
    {
        $none = ['fee' => 0.0, 'name' => null];
        $own = array_map(fn ($s) => is_array($s['turnaround'] ?? null) ? $s['turnaround'] : null, $setups);
        if ((blank($id) && blank($name)) || ($own && ! array_filter($own, fn ($t) => ($t['enabled'] ?? true) !== false))) {
            return $none;
        }

        $list = $this->turnaroundList($own);
        $item = filled($id) ? collect($list)->first(fn ($t) => (string) ($t['id'] ?? '') === (string) $id) : null;
        $wanted = strtolower(trim((string) (is_scalar($name) ? $name : '')));
        if (! $item && $wanted !== '') {
            $item = collect($list)->first(fn ($t) => strtolower(trim((string) ($t['name'] ?? ''))) === $wanted)
                ?? collect($list)->first(fn ($t) => strtolower((string) ($t['code'] ?? '')) === $wanted || str_contains(strtolower((string) ($t['name'] ?? '')), $wanted));
        }
        $item ??= $list[0] ?? null;

        // The name is the server's as well, so a faster name cannot be paired with a cheaper id.
        return $item ? ['fee' => round($this->number($item['additional_fee'] ?? $item['price'] ?? 0), 2), 'name' => (string) ($item['name'] ?? '')] : $none;
    }

    /** The turnaround choices for these products: their own ones, else the store's. */
    private function turnaroundList(array $own): array
    {
        $store = $this->active($this->config('getTurnaround'));
        $keyOf = fn (array $o) => strtolower(trim((string) (($o['id'] ?? '') ?: ($o['name'] ?? ''))));
        $custom = [];
        $usesStore = false;
        foreach ($own as $config) {
            if ($config && ($config['enabled'] ?? true) === false) {
                continue;
            }
            if (! $config || empty($config['options']) || ! is_array($config['options'])) {
                $usesStore = true;
                continue;
            }
            foreach ($config['options'] as $option) {
                $key = is_array($option) && ($option['checked'] ?? true) !== false ? $keyOf($option) : '';
                // Same option on several products: the highest fee.
                if ($key !== '' && (! isset($custom[$key]) || $this->number($option['price'] ?? 0) > $this->number($custom[$key]['price'] ?? 0))) {
                    $custom[$key] = $option;
                }
            }
        }
        if (! $custom) {
            return $store;
        }

        $out = [];
        $used = [];
        foreach ($store as $item) {
            [$id, $code, $name] = array_map(fn ($k) => strtolower(trim((string) ($item[$k] ?? ''))), ['id', 'code', 'name']);
            $match = $custom[$id] ?? ($code !== '' ? ($custom[$code] ?? null) : null) ?? $custom[$name] ?? collect($custom)->first(function ($o) use ($name) {
                $own = strtolower(trim((string) ($o['name'] ?? '')));

                return ($own !== '' && $own === $name) || collect(['rush', 'express', 'standard'])->contains(fn ($w) => str_contains($own, $w) && str_contains($name, $w));
            });
            $storeFee = $this->number($item['additional_fee'] ?? $item['price'] ?? 0);
            if ($match) {
                $used[$keyOf($match)] = true;
                $fee = trim((string) ($match['price'] ?? '')) !== '' ? $this->number($match['price']) : $storeFee;
                $fee = $usesStore ? max($fee, $storeFee) : $fee;
                $out[] = ['name' => ($match['name'] ?? '') ?: ($item['name'] ?? ''), 'additional_fee' => $fee, 'price' => $fee] + $item;
            } elseif ($usesStore) {
                $out[] = $item;
            }
        }
        foreach ($custom as $key => $option) {
            if (! isset($used[$key])) {
                $fee = $this->number($option['price'] ?? 0);
                $out[] = ['id' => ($option['id'] ?? '') ?: $key, 'name' => ($option['name'] ?? '') ?: 'Standard Production', 'additional_fee' => $fee, 'price' => $fee];
            }
        }

        return $out ?: $store;
    }

    // ── Delivery ────────────────────────────────────────────────────────────

    /** Local delivery to one address. Null when it is too far or the address is not known. */
    public function localDelivery(mixed $address, ?string $method): ?float
    {
        $settings = $this->deliverySettings();
        $miles = $this->milesToStore($address);
        if ($miles === null || $miles > (float) ($settings['max_delivery_radius'] ?? 10)) {
            return null;
        }
        $option = $this->deliveryOption($method);
        $tiers = $this->tiers($option['mileage_tiers'] ?? null) ?: $this->tiers($settings['mileage_tiers'] ?? null);

        return round($this->mileagePrice($miles, $tiers) + $this->number($option['upcharge'] ?? $option['pricing'] ?? 0), 2);
    }

    /** The panels' checkout: one flat method, without an address calculation. Null when it is not offered. */
    public function flatMethod(?string $method): ?float
    {
        $wanted = strtolower(trim((string) $method));
        if ($wanted === '') {
            return null;
        }
        foreach (DeliveryTime::where('status', true)->get() as $time) {
            $t = $time->toArray();
            if (in_array($wanted, array_map(fn ($k) => strtolower((string) ($t[$k] ?? '')), ['id', 'code', 'label', 'name']), true)) {
                $tiers = $this->tiers($t['mileage_tiers'] ?? null);
                $base = $tiers ? $this->mileagePrice(2.5, $tiers) : (float) ($t['pricing'] ?? 15);

                return round($base + $this->number($t['upcharge'] ?? 0), 2);
            }
        }
        $flat = ShippingMethod::where('is_active', true)->get()
            ->first(fn ($m) => in_array($wanted, [strtolower((string) $m->code), strtolower((string) $m->name), (string) $m->id], true));

        return $flat ? round((float) $flat->base_rate, 2) : null;
    }

    /** Standard runs are the only ones a "free delivery" plan covers. */
    public function isStandardRun(?string $method): bool
    {
        $option = $this->deliveryOption($method);
        $name = strtolower((string) (($option['label'] ?? '') ?: ($option['name'] ?? '')));

        return ! preg_match('/priority|direct|rush|express|same[ -]day/', $name)
            && $this->number($option['upcharge'] ?? $option['pricing'] ?? 0) <= 0
            && (bool) preg_match('/standard|scheduled|regular/', $name);
    }

    private function deliveryOption(?string $method): array
    {
        $options = DeliveryTime::where('status', true)->orderBy('priority')->get()->map->toArray()->all() ?: [
            ['id' => 1, 'name' => 'Scheduled Delivery', 'upcharge' => 0], ['id' => 2, 'name' => 'Priority Delivery', 'upcharge' => 2], ['id' => 3, 'name' => 'Direct Delivery', 'upcharge' => 10],
        ];
        $wanted = strtolower(trim((string) $method));
        foreach ($options as $option) {
            if ($wanted !== '' && in_array($wanted, [(string) $option['id'], strtolower((string) ($option['label'] ?? '')), strtolower((string) ($option['name'] ?? ''))], true)) {
                return $option;
            }
        }

        return collect($options)->first(fn ($o) => str_contains(strtolower((string) (($o['label'] ?? '') ?: ($o['name'] ?? ''))), 'standard')) ?? $options[0];
    }

    private function deliverySettings(): array
    {
        $saved = SiteSetting::query()->first()?->delivery_settings;
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;

        return is_array($saved) && $saved ? $saved : ['max_delivery_radius' => 10, 'mileage_tiers' => [['min_miles' => 0, 'max_miles' => 5, 'price' => 15], ['min_miles' => 6, 'max_miles' => 10, 'price' => 20]]];
    }

    private function tiers(mixed $tiers): array
    {
        $tiers = is_string($tiers) ? json_decode($tiers, true) : $tiers;

        return is_array($tiers) ? array_values(array_filter($tiers, 'is_array')) : [];
    }

    private function mileagePrice(float $miles, array $tiers): float
    {
        $tiers = $tiers ?: [['min_miles' => 0, 'max_miles' => 5, 'price' => 15], ['min_miles' => 6, 'max_miles' => 10, 'price' => 20], ['min_miles' => 11, 'max_miles' => 15, 'price' => 25], ['min_miles' => 16, 'max_miles' => 20, 'price' => 30], ['min_miles' => 21, 'max_miles' => 25, 'price' => 35]];
        foreach ($tiers as $tier) {
            if ($miles >= (float) ($tier['min_miles'] ?? 0) && $miles <= (float) ($tier['max_miles'] ?? 0)) {
                return (float) ($tier['price'] ?? 0);
            }
        }
        $last = end($tiers);

        return (float) ($miles > (float) ($last['max_miles'] ?? 0) ? ($last['price'] ?? 0) : ($tiers[0]['price'] ?? 15));
    }

    public function milesToStore(mixed $address): ?float
    {
        $from = $this->coordinates($address);
        if (! $from) {
            return null;
        }
        $stores = StorePickupLocation::active()->pickupEnabled()->get()->map->toArray()->all() ?: [
            ['latitude' => 33.6223, 'longitude' => -84.3688], ['latitude' => 33.7042, 'longitude' => -84.5518], ['latitude' => 33.8821, 'longitude' => -84.4891], ['latitude' => 33.4473, 'longitude' => -84.1469],
        ];
        $best = null;
        foreach ($stores as $store) {
            $to = (float) ($store['latitude'] ?? 0) != 0.0 && (float) ($store['longitude'] ?? 0) != 0.0
                ? [(float) $store['latitude'], (float) $store['longitude']]
                : $this->coordinates($store);
            if ($to) {
                $dLat = deg2rad($to[0] - $from[0]);
                $dLng = deg2rad($to[1] - $from[1]);
                $a = sin($dLat / 2) ** 2 + cos(deg2rad($from[0])) * cos(deg2rad($to[0])) * sin($dLng / 2) ** 2;
                $miles = 3959 * 2 * atan2(sqrt($a), sqrt(1 - $a));
                $best = $best === null ? $miles : min($best, $miles);
            }
        }

        return $best === null ? null : round($best, 1);
    }

    /** The storefront's own address table. Coordinates sent by the browser are ignored. */
    private function coordinates(mixed $address): ?array
    {
        if (is_object($address) && method_exists($address, 'toArray')) {
            $address = $address->toArray();
        }
        if (is_array($address)) {
            $pick = fn (string ...$keys) => collect($keys)->map(fn ($k) => $address[$k] ?? null)->first(fn ($v) => is_scalar($v) && trim((string) $v) !== '');
            $address = implode(' ', array_filter([$pick('address', 'street', 'address_line_1', 'address_line1'), $pick('address_line_2', 'suite'), $pick('city'), $pick('state'), $pick('zip', 'zip_code', 'postal_code'), $pick('country')]));
        }
        $text = strtolower(trim((string) (is_scalar($address) ? $address : '')));
        if ($text === '') {
            return null;
        }
        $zip = preg_match('/\b(\d{5})\b/', $text, $m) ? $m[1] : '';
        $has = fn (string $t) => str_contains($text, $t);
        $zipIs = fn (string $p) => $zip !== '' && str_starts_with($zip, $p);

        $places = [
            [$zip === '90265' || $has('malibu'), 34.0259, -118.7798], [$has('santa monica') || $zip === '90401', 34.0195, -118.4912], [$has('los angeles') || $zipIs('900') || $zipIs('901'), 34.0522, -118.2437],
            [$has('san francisco') || $zipIs('941'), 37.7749, -122.4194], [$has('san diego') || $zipIs('921'), 32.7157, -117.1611], [$has('san jose') || $zipIs('951'), 37.3382, -121.8863],
            [$has('las vegas') || $zipIs('891'), 36.2718, -115.2869], [$has('doral') || $has('miami') || $zipIs('331'), 25.7981, -80.3548], [$has('forest park') || $zip === '30297', 33.6223, -84.3688],
            [$has('mcdonough') || $zip === '30253', 33.4473, -84.1469], [$has('smyrna') || $zip === '30080', 33.8839, -84.5144], [$has('norcross') || $zip === '30093', 33.9189, -84.1894],
            [$has('atlanta') || $zipIs('303'), 33.7490, -84.3880],
        ];
        foreach ($places as [$match, $lat, $lng]) {
            if ($match) {
                return [$lat, $lng];
            }
        }
        foreach (self::ZIP_STATES as [$min, $max, $state]) {
            if ($zip !== '' && (int) $zip >= $min && (int) $zip <= $max) {
                return self::STATES[$state];
            }
        }
        if (preg_match('/\b(california|ca|georgia|ga|nevada|nv|florida|fl|new york|ny|texas|tx|illinois|il|washington|wa)\b/', $text, $m)) {
            return self::STATES[self::STATE_CODES[$m[1]] ?? $m[1]];
        }

        return null;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function config(string $method): array
    {
        $data = app(EcommerceConfigController::class)->{$method}()->getData(true)['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    private function active(array $rows): array
    {
        return array_values(array_filter($rows, fn ($r) => is_array($r) && in_array($r['status'] ?? null, [true, 1, '1', 'active'], true)));
    }

    private function number(mixed $value): float
    {
        return max(0.0, (float) (is_numeric($value) ? $value : preg_replace('/[^0-9.]/', '', (string) (is_scalar($value) ? $value : 0))));
    }
}
