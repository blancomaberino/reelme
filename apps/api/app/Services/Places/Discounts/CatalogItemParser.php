<?php

namespace App\Services\Places\Discounts;

use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * One item of Divicuenta's list, checked and put in our words.
 *
 * A field that is absent means what the list says it means (no end date: it does
 * not end). A field that is there and makes no sense drops the item: reading a
 * broken end date as "no end date" would show an expired discount for ever.
 */
class CatalogItemParser
{
    /** Issuer in the list => the name people know it by. An unknown one is dropped. */
    private const ISSUERS = [
        'brou' => 'BROU', 'santander' => 'Santander', 'itau' => 'Itaú', 'scotiabank' => 'Scotiabank', 'bbva' => 'BBVA',
        'oca' => 'OCA', 'creditel' => 'Creditel', 'anda' => 'ANDA', 'prex' => 'Prex', 'midinero' => 'Midinero',
        'passcard' => 'Pass Card', 'clubdeleste' => 'Club del Este', 'cabal' => 'Cabal', 'visa' => 'Visa', 'mastercard' => 'Mastercard',
    ];

    private const DAYS = ['domingos', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados'];

    private const CAP_PERIODS = [
        'ticket' => 'por compra', 'dia' => 'por día', 'semana' => 'por semana', 'mes' => 'por mes', 'promo' => 'en total',
    ];

    private const MAX_POINTS = 100;

    /** Whether the item is about eating out; the list also has shops, pharmacies and the rest. */
    public function isGastronomy(mixed $item): bool
    {
        return is_array($item) && (
            ($item['kind'] ?? null) === 'gastronomia'
            // The list files Itaú's exclusive restaurants under "otros".
            || (is_string($item['category'] ?? null) && str_contains(mb_strtolower($item['category']), 'restaurante'))
        );
    }

    /** The discount, or null when the item cannot be trusted. */
    public function parse(mixed $item): ?CatalogDiscount
    {
        if (! is_array($item)) {
            return null;
        }

        $id = $item['id'] ?? null;
        $issuer = is_string($item['issuer'] ?? null) ? $item['issuer'] : '';
        $merchant = $this->text($item['merchant'] ?? null, 160);
        $title = $this->text($item['title'] ?? null, 600);
        $startsOn = $this->date($item['startsOn'] ?? null);
        $endsOn = $this->date($item['endsOn'] ?? null);
        $departments = $item['departments'] ?? [];
        $points = $this->points($item['points'] ?? []);

        if (! is_string($id) || ! Str::isUuid($id) || ! isset(self::ISSUERS[$issuer]) || $merchant === '' || $title === ''
            || $startsOn === false || $endsOn === false || $points === null
            || ! is_array($departments) || array_filter($departments, is_string(...)) !== $departments || array_diff($departments, Departments::NAMES) !== []
            // Only for buying online: nothing to use at the table.
            || ($item['channel'] ?? null) === 'online') {
            return null;
        }

        [$percent, $upTo] = $this->percent($item);

        return new CatalogDiscount(
            externalId: Str::lower($id),
            issuer: $issuer,
            card: self::ISSUERS[$issuer],
            merchant: $merchant,
            terms: $this->terms($title, $item),
            percent: $percent,
            upTo: $upTo,
            startsOn: $startsOn,
            endsOn: $endsOn,
            departments: array_values(array_unique($departments)),
            points: $points,
            pointsIncomplete: is_int($item['placeCount'] ?? null) && $item['placeCount'] > count($points),
        );
    }

    /** One line of plain text: no markup, no control or direction-changing characters. */
    private function text(mixed $value, int $max): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        // Only real tags: strip_tags would cut "compras <$2000, tope $500" at the "<".
        $plain = (string) preg_replace('/<\/?[a-z][^>]*>/i', '', $value);
        $plain = (string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $plain);

        return trim(Str::limit(trim($plain), $max - 1, '…'));
    }

    /** @return string|null|false The day, null when there is none, false when it is not a day. */
    private function date(mixed $value): string|null|false
    {
        if ($value === null) {
            return null;
        }
        // Four digits from 1000: PHP takes the year 0 and Postgres does not.
        $date = is_string($value) && preg_match('/^[12]\d{3}-\d\d-\d\d$/D', $value) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $date !== false && $date->format('Y-m-d') === $value ? $value : false;
    }

    /**
     * @return list<array{lat: float, lng: float}>|null null when any of them is not a point in Uruguay
     */
    private function points(mixed $value): ?array
    {
        if (! is_array($value) || count($value) > self::MAX_POINTS) {
            return null;
        }

        $points = [];
        foreach ($value as $point) {
            [$lng, $lat] = is_array($point) && count($point) === 2 ? array_values($point) : [null, null];
            if (! is_numeric($lat) || ! is_numeric($lng) || $lat < -35.2 || $lat > -29.9 || $lng < -58.6 || $lng > -53.0) {
                return null;
            }
            $points[] = ['lat' => (float) $lat, 'lng' => (float) $lng];
        }

        return $points;
    }

    /**
     * The best percent off, and whether other cards of the bank get less.
     *
     * @param  array<mixed>  $item
     * @return array{int|null, bool}
     */
    private function percent(array $item): array
    {
        if (($item['benefit'] ?? null) !== 'percent' || ! is_array($item['rules'] ?? null)) {
            return [null, false];
        }

        $values = array_unique(array_filter(
            array_map(fn (mixed $rule) => is_array($rule) ? ($rule['value'] ?? null) : null, $item['rules']),
            fn (mixed $value) => is_int($value) && $value >= 1 && $value <= 100,
        ));

        return $values === [] ? [null, false] : [max($values), count($values) > 1];
    }

    /**
     * The bank's own words, after the two things that change whether to go today
     * and that they often leave to the small print.
     *
     * @param  array<mixed>  $item
     */
    private function terms(string $title, array $item): string
    {
        $first = [];

        $days = array_values(array_unique(array_filter(
            is_array($item['weekdays'] ?? null) ? $item['weekdays'] : [],
            fn (mixed $day) => is_int($day) && isset(self::DAYS[$day]),
        )));
        if ($days !== [] && count($days) < 7) {
            // Monday first, as people here say them.
            usort($days, fn (int $a, int $b) => ($a + 6) % 7 <=> ($b + 6) % 7);
            $names = array_map(fn (int $day) => self::DAYS[$day], $days);
            $last = array_pop($names);
            $first[] = 'Solo '.($names === [] ? $last : implode(', ', $names).' y '.$last).'.';
        }

        $amount = is_array($item['cap'] ?? null) ? ($item['cap']['amount'] ?? null) : null;
        if (is_int($amount) && $amount > 0) {
            $per = is_string($item['cap']['per'] ?? null) ? (self::CAP_PERIODS[$item['cap']['per']] ?? '') : '';
            $first[] = trim('Tope $ '.number_format($amount, 0, ',', '.').' '.$per).'.';
        }

        return implode(' ', [...$first, $title]);
    }
}
