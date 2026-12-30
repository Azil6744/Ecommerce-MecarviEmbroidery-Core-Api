<?php

namespace App\Support;

use App\Models\EcommerceOrder;
use App\Models\FooterContent;
use App\Models\OrderIntake;
use App\Models\StorePickupLocation;
use Carbon\Carbon;

/** The values of the "items dropped off" and "items picked up" emails, read from the intake form. */
final class EmailIntakeData
{
    /** @param string $part drop_off or pick_up */
    public static function values(OrderIntake $intake, string $part): array
    {
        $drop = $part === 'drop_off';
        $info = (array) $intake->{$part};
        $customer = (array) $intake->customer;
        $quantity = $drop ? 'receivedQty' : 'pickedUpQty';
        $items = array_values(array_filter((array) $intake->items, fn ($it) => (int) ($it[$quantity] ?? 0) > 0));
        $picked = array_sum(array_map(fn ($it) => (int) $it[$quantity], $items));
        $received = array_sum(array_map(fn ($it) => (int) ($it['receivedQty'] ?? 0), (array) $intake->items));
        $order = self::order($intake);
        $store = self::store();

        return [
            'customer_number' => self::text($customer['customerNumber'] ?? ''),
            'customer_phone' => null, // kept off, so no text message goes out
            'intake_phone' => self::text($customer['phone'] ?? ''),
            'order_date' => ($order ? EmailOrderData::day($order->order_date ?: $order->created_at) : self::day($intake->order_date)) ?? '',
            // The button only when the number is a real order of this customer.
            'order_url' => $order ? rtrim((string) (config('services.user_panel.url') ?: url('/')), '/') . '/orders/' . urlencode($order->order_number) : '',
            'handed_at' => self::handedAt($info, $drop ? ' • ' : "\n"),
            'dropped_off_by' => self::text($info['byCustomer'] ?? '') ?: ($customer['name'] ?? ''),
            'picked_up_by' => self::text($info['byCustomer'] ?? '') ?: ($customer['name'] ?? ''),
            'pickup_location_name' => $store['name'],
            'pickup_address' => $store['address'],
            'items_count' => $received >= $picked && $received > 0 ? "{$picked} of {$received}" : (string) $picked,
            'intake_items' => array_map(fn ($it) => [
                'name' => self::name($it),
                'options' => implode(' • ', array_filter([self::text($it['color'] ?? ''), self::text($it['size'] ?? '')])),
                'condition' => self::text($it['condition'] ?? '') ?: '—',
                'notes' => self::text($it['notes'] ?? '') ?: 'None',
                'quantity' => (int) $it[$quantity],
                'image' => self::photo($it),
            ], $items),
        ];
    }

    /** The form saves "-" for an empty field. */
    private static function text(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return in_array($value, ['-', '—', '–'], true) ? '' : $value;
    }

    /** "Gildan hoodie": the brand, unless the title already has it. */
    private static function name(array $item): string
    {
        $title = self::text($item['title'] ?? $item['name'] ?? '') ?: 'Item';
        $brand = self::text($item['brand'] ?? '');

        return $brand !== '' && stripos($title, $brand) === false ? "{$brand} {$title}" : $title;
    }

    private static function photo(array $item): string
    {
        foreach ([...array_values((array) ($item['photos'] ?? [])), $item['image'] ?? null] as $photo) {
            $photo = is_array($photo) ? ($photo['url'] ?? $photo['src'] ?? $photo['data'] ?? null) : $photo;
            if (($small = EmailPhotos::thumb($photo, 144, 124, true)) !== '') {
                return $small;
            }
        }

        return '';
    }

    private static function day(mixed $date): ?string
    {
        try {
            return self::text($date) === '' ? null : Carbon::parse((string) $date)->format('M j, Y');
        } catch (\Throwable) {
            return null;
        }
    }

    /** The day on the form; the time is known when the form is saved on that same day. */
    private static function handedAt(array $info, string $between): string
    {
        $now = Carbon::now(EmailDesignData::ZONE);
        $day = self::day($info['date'] ?? null) ?? $now->format('M j, Y');
        $time = self::text($info['time'] ?? '');
        try {
            $time = $time !== '' ? Carbon::parse($time)->format('g:i A') . ' ET' : ($day === $now->format('M j, Y') ? $now->format('g:i A') . ' ET' : '');
        } catch (\Throwable) {
            $time = '';
        }

        return $time !== '' ? $day . $between . $time : $day;
    }

    private static function order(OrderIntake $intake): ?EcommerceOrder
    {
        $number = ltrim(trim((string) $intake->order_number), '#');
        $email = strtolower(trim((string) (((array) $intake->customer)['email'] ?? '')));

        return $number === '' || $email === '' ? null : EcommerceOrder::whereIn('order_number', [$number, '#' . $number])->whereRaw('LOWER(customer_email) = ?', [$email])->first();
    }

    /** The main store: the first active pickup location, or the company address of the website footer. */
    public static function store(): array
    {
        $store = StorePickupLocation::active()->whereNotNull('address')->where('address', '!=', '')->orderBy('id')->first();
        $footer = $store ? null : FooterContent::query()->first();
        $address = $store?->address ?: ($footer?->corporate_address ?: $footer?->company_address);

        return [
            'name' => $store?->name ?: 'Mecarvi Embroidery',
            'address' => implode("\n", AddressLines::from($address ?: '233 Stray Way Circle, Suite B, McDonough, GA 30253')),
        ];
    }
}
