<?php

namespace App\Support;

/**
 * Turns any saved address (fields, JSON, multi-line or comma separated text) into display lines:
 * street / "City, ST ZIP" / country. The recipient name and phone number are never part of the lines.
 */
class AddressLines
{
    private const STREET_WORD = '(?:street|st|avenue|ave|road|rd|drive|dr|lane|ln|court|ct|circle|cir|boulevard|blvd|way|terrace|ter|place|pl|parkway|pkwy|highway|hwy|trail|trl|square|sq|loop|run|pike|cove|point|plaza)\.?';
    private const PLACE_WORD = '(?:house|block|flat|suite|ste|apt|apartment|unit|floor|box|building|bldg)';
    private const ZIP = '\d{5}(?:-\d{4})?';
    private const PHONE = '[+(]?\d[\d\s().-]{5,}';

    /** @return string[] */
    public static function from($raw): array
    {
        if (is_string($raw) && str_starts_with(trim($raw), '{')) {
            $raw = json_decode($raw, true);
        }
        if (is_array($raw)) {
            $get = function (string ...$keys) use ($raw): string {
                foreach ($keys as $key) {
                    if (is_scalar($raw[$key] ?? null) && trim((string) $raw[$key]) !== '') {
                        return trim((string) $raw[$key]);
                    }
                }

                return '';
            };
            $street = self::join([$get('street', 'address_line_1', 'address_line1', 'address', 'line1'), $get('suite', 'address_line_2', 'address_line2', 'line2')]);
            $country = self::dropPhone($get('country'));
            $city = $get('city');
            if ($city !== '') {
                return self::build($street, $city, $get('state', 'region'), $get('zip', 'postal_code', 'zip_code'), $country);
            }
            $lines = self::fromText($street);
            if ($country !== '' && ! in_array(strtolower($country), array_map('strtolower', $lines), true)) {
                $lines[] = $country;
            }

            return $lines;
        }

        return self::fromText((string) $raw);
    }

    private static function fromText(string $text): array
    {
        $rows = self::clean(preg_split('/\R/', $text));
        // Orders save the recipient on the first line; the page already shows the customer's name.
        if (count($rows) > 2 && ! preg_match('/^\d|\b(?:' . self::STREET_WORD . '|' . self::PLACE_WORD . ')(?=\s|,|$)/i', $rows[0])) {
            array_shift($rows);
        }
        $parts = self::clean(explode(',', implode(',', $rows)));
        $parts = array_values(array_filter($parts, fn ($p, $i) => $i === 0 || ! preg_match('/^' . self::PHONE . '$/', $p) || preg_match('/^' . self::ZIP . '$/', $p), ARRAY_FILTER_USE_BOTH));

        for ($i = count($parts) - 1; $i > 0; $i--) {
            $before = array_slice($parts, 0, $i);
            $rest = array_slice($parts, $i + 1);
            // "McDonough", "GA", "30253"
            if ($i > 1 && preg_match('/^' . self::ZIP . '$/', $parts[$i]) && ! preg_match('/\d/', $parts[$i - 1])) {
                array_pop($before);

                return self::split($before, $parts[$i - 1], $parts[$i], $rest);
            }
            // "McDonough", "GA 30253" (the country may follow without a comma)
            if (preg_match('/^([A-Za-z]{2}|[A-Za-z][A-Za-z .]*?)\s+(' . self::ZIP . ')(?:\s+(.+))?$/', $parts[$i], $m)) {
                if (! empty($m[3])) {
                    array_unshift($rest, $m[3]);
                }
                // "812 Kohl drive", "McDonough GA 30253"
                if (preg_match('/^\d/', end($before)) && preg_match('/^(.+)\s+([A-Za-z]{2})$/', $m[1], $c)) {
                    return self::build(self::join($before), $c[1], $c[2], $m[2], self::dropPhone(self::join($rest)));
                }

                return self::split($before, $m[1], $m[2], $rest);
            }
        }

        return count($parts) <= 2 ? $parts : [self::join(array_slice($parts, 0, -1)), self::dropPhone((string) end($parts))];
    }

    private static function split(array $before, string $state, string $zip, array $rest): array
    {
        $city = (string) array_pop($before);
        // "John Greene 237 Bella Vista Terrace McDonough": the street and city share one part.
        if (preg_match('/^(.*?)(\d+\s.+)$/', $city, $m)
            && (preg_match('/^(.*\b' . self::STREET_WORD . ')\s+([A-Za-z][A-Za-z .\'-]*)$/i', $m[2], $c) || preg_match('/^(.*)\s+([A-Za-z][A-Za-z.\'-]*)$/', $m[2], $c))) {
            $before[] = $c[1];
            $city = $c[2];
        }

        return self::build(self::join($before), $city, $state, $zip, self::dropPhone(self::join($rest)));
    }

    private static function build(string $street, string $city, string $state, string $zip, string $country): array
    {
        // Some customers type the city, state and ZIP into the street box as well; show them once.
        if ($city !== '' && $zip !== '') {
            $again = preg_quote($city, '/') . '[\s,]+' . ($state !== '' ? preg_quote($state, '/') . '[\s,]+' : '') . preg_quote($zip, '/');
            $street = self::join(self::clean(explode(',', (string) preg_replace('/[\s,]*\b' . $again . '\b/i', ',', $street))));
        }
        $state = strlen($state) === 2 ? strtoupper($state) : $state;

        return array_values(array_filter([$street, self::join([$city, trim("$state $zip")]), $country], fn ($l) => $l !== ''));
    }

    private static function dropPhone(string $text): string
    {
        return trim((string) preg_replace('/(^|[\s,]+)' . self::PHONE . '$/', '', $text));
    }

    private static function join(array $parts): string
    {
        return implode(', ', self::clean($parts));
    }

    private static function clean(array $parts): array
    {
        return array_values(array_filter(array_map(fn ($p) => trim((string) $p), $parts), fn ($p) => $p !== ''));
    }
}
