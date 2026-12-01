<?php

namespace App\Support;

use App\Models\EcommerceOrder;

class ReplacementAddress
{
    private const FIELDS = ['name', 'street', 'suite', 'city', 'state', 'zip', 'country', 'phone'];

    /** Orders store the address as JSON or as one line of text; both become the same array. */
    public static function fromOrder(?EcommerceOrder $order): array
    {
        $raw = $order?->shipping_address;
        $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($data)) {
            $data = ['street' => (string) $raw];
        }
        $address = self::normalize($data);
        $address['name'] = $address['name'] ?: (string) ($order?->customer_name ?? '');
        $address['phone'] = $address['phone'] ?: (string) ($order?->customer_phone ?? '');

        return $address;
    }

    public static function normalize(array $data): array
    {
        $street = $data['street'] ?? $data['address'] ?? $data['address_line_1'] ?? $data['line1'] ?? '';
        if (is_string($street) && str_starts_with(trim($street), '{') && is_array($nested = json_decode($street, true))) {
            $data = array_merge($data, array_filter($nested));
            $street = $nested['street'] ?? $nested['address'] ?? '';
        }

        $out = [];
        foreach (self::FIELDS as $field) {
            $value = match ($field) {
                'street' => $street,
                'suite' => $data['suite'] ?? $data['address_line_2'] ?? $data['line2'] ?? '',
                'zip' => $data['zip'] ?? $data['postal_code'] ?? $data['zip_code'] ?? '',
                default => $data[$field] ?? '',
            };
            $out[$field] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $out;
    }

    /** The destination differs. Recipient name and phone do not move the parcel, but a new name does change who gets it. */
    public static function differs(array $a, array $b): bool
    {
        $clean = fn ($v) => preg_replace('/[^a-z0-9]+/', '', strtolower((string) $v));
        foreach (['name', 'street', 'suite', 'city', 'state', 'zip', 'country'] as $field) {
            if ($clean($a[$field] ?? '') !== $clean($b[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    public static function cityLine(array $a): string
    {
        return implode(', ', array_filter([$a['city'] ?? '', trim(($a['state'] ?? '') . ' ' . ($a['zip'] ?? '')), $a['country'] ?? '']));
    }
}
