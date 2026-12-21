<?php

namespace App\Services\Places\Discounts;

use Illuminate\Support\Str;

/**
 * A venue's name split into the words that identify it and the words that only
 * say what or where it is: "Pizzería Trouville Pocitos" is `trouville`, a
 * `pizzeria`. A bank and Google rarely write the second kind the same way.
 */
final readonly class VenueName
{
    private const FILLER = ['a', 'al', 'and', 'by', 'con', 'da', 'de', 'del', 'di', 'e', 'el', 'en', 'la', 'las', 'lo', 'los', 'the', 'y'];

    /** Word in a name => the kind of venue it says it is. */
    private const KINDS = [
        'bar' => 'bar', 'bares' => 'bar', 'pub' => 'bar', 'cerveceria' => 'bar', 'brewery' => 'bar', 'cantina' => 'bar',
        'cafe' => 'cafe', 'cafeteria' => 'cafe', 'cafeterias' => 'cafe', 'coffee' => 'cafe',
        'pizza' => 'pizza', 'pizzas' => 'pizza', 'pizzeria' => 'pizza', 'pizzerias' => 'pizza',
        'heladeria' => 'helado', 'heladerias' => 'helado', 'helado' => 'helado', 'helados' => 'helado', 'gelateria' => 'helado',
        'sushi' => 'sushi', 'panaderia' => 'panaderia', 'bakery' => 'panaderia', 'confiteria' => 'panaderia', 'pasteleria' => 'panaderia',
        'parrilla' => 'parrilla', 'parrillada' => 'parrilla', 'grill' => 'parrilla', 'steakhouse' => 'parrilla',
        'hotel' => 'hotel', 'hostel' => 'hotel', 'resort' => 'hotel', 'spa' => 'hotel', 'casino' => 'hotel',
        // Any place that serves food may add one of these, so they rule nothing out.
        'restaurante' => null, 'restaurantes' => null, 'restaurant' => null, 'resto' => null, 'restobar' => null,
        'bistro' => null, 'cocina' => null, 'comida' => null, 'comidas' => null, 'gastronomia' => null, 'gastronomico' => null,
        'delivery' => null, 'food' => null, 'house' => null, 'parador' => null, 'club' => null, 'shopping' => null, 'mall' => null,
        'sucursal' => null, 'local' => null, 'uruguay' => null, 'uy' => null,
    ];

    /** Neighbourhoods and towns: which branch it is, when the name says. */
    private const PLACES = [
        'punta del diablo', 'punta del este', 'punta carretas', 'punta gorda', 'parque batlle', 'parque rodo', 'ciudad vieja',
        'jose ignacio', 'tres cruces', 'barrio sur', 'la paloma', 'la pedrera', 'la barra', 'manantiales', 'piriapolis',
        'carrasco', 'pocitos', 'palermo', 'malvin', 'cordon', 'buceo', 'centro', 'prado',
    ];

    /**
     * @param  list<string>  $words  what identifies it, sorted; empty for "Heladerías"
     * @param  list<string>  $kinds  what kinds of venue it says it is
     * @param  list<string>  $areas  neighbourhoods and towns it names
     */
    private function __construct(public string $full, public array $words, public array $kinds, public array $areas) {}

    public static function of(string $name): self
    {
        // Apostrophes join ("L'Auberge" is one word); everything else separates.
        $plain = (string) preg_replace("/['’‘`´]/u", '', $name);
        $plain = Str::of($plain)->ascii()->lower()->toString();
        $full = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $plain));

        $located = (string) preg_replace('/\bpde\b/', 'punta del este', $full);
        preg_match_all('/\b('.implode('|', self::PLACES).')\b/', $located, $areas);
        $words = trim((string) preg_replace('/\b('.implode('|', [...self::PLACES, 'mvd', ...Departments::plainNames()]).')\b/', ' ', $located));
        $words = $words === '' ? [] : array_values(array_unique((array) preg_split('/\s+/', $words)));

        $kinds = array_values(array_unique(array_filter(array_map(fn (string $w) => self::KINDS[$w] ?? null, $words))));
        $words = array_values(array_filter(
            $words,
            fn (string $w) => ! in_array($w, self::FILLER, true) && ! array_key_exists($w, self::KINDS),
        ));
        sort($words);

        return new self($full, $words, $kinds, array_values(array_unique($areas[1])));
    }

    /** The same venue by name alone. */
    public function sameAs(self $other): bool
    {
        if ($this->words !== []) {
            return $this->words === $other->words;
        }

        // Nothing identifies "Sushi Club" but the whole of it. One generic word on
        // its own is a category, never a venue.
        return $this->full === $other->full && str_contains($this->full, ' ');
    }

    /** One name is the other plus something: "Freddo" and "Freddo Plaza Italia". Only means anything at the same spot. */
    public function overlaps(self $other): bool
    {
        [$short, $long] = count($this->words) <= count($other->words)
            ? [$this->words, $other->words]
            : [$other->words, $this->words];

        // A single short word ("Rey") is in too many names to say much.
        if ($short === [] || (count($short) === 1 && strlen($short[0]) < 4)) {
            return false;
        }

        return array_diff($short, $long) === [];
    }

    /**
     * This one is in every neighbourhood the other names. Without a point that is
     * all there is to tell "Rex La Barra" from the Rex of another town. The city says
     * it only for a name that does not: "Rex La Barra" is not in Punta del Este.
     */
    public function isInAreasOf(self $other, ?string $city): bool
    {
        $areas = $this->areas !== [] ? $this->areas : self::of((string) $city)->areas;

        return array_diff($other->areas, $areas) === [];
    }

    /** Both say what they are and they disagree: "Alison Café" and "Alison Pizza". */
    public function conflictsWith(self $other): bool
    {
        return $this->kinds !== [] && $other->kinds !== [] && array_intersect($this->kinds, $other->kinds) === [];
    }
}
