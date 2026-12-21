<?php

namespace App\Services\Places\Discounts;

use Illuminate\Support\Str;

/** Uruguay's departments, by the name Divicuenta uses. */
final class Departments
{
    public const NAMES = [
        'Artigas', 'Canelones', 'Cerro Largo', 'Colonia', 'Durazno', 'Flores', 'Florida', 'Lavalleja',
        'Maldonado', 'Montevideo', 'Paysandú', 'Río Negro', 'Rivera', 'Rocha', 'Salto', 'San José',
        'Soriano', 'Tacuarembó', 'Treinta y Tres',
    ];

    /**
     * The department a place is in, from the first text that names one. Geocoders
     * write it in the post's language: "Departamento de Maldonado", "Maldonado
     * Department". The whole text has to be the name, so the street or town called
     * after a department does not count as being in it.
     */
    public static function of(?string ...$texts): ?string
    {
        foreach ($texts as $text) {
            $plain = trim((string) preg_replace('/\b(departamento|department|depto|de|of)\b/', ' ', self::plain((string) $text)));
            foreach (self::NAMES as $name) {
                if (self::plain($name) === (string) preg_replace('/\s+/', ' ', $plain)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /** @return list<string> The names as they read in lower case without accents. */
    public static function plainNames(): array
    {
        return array_map(self::plain(...), self::NAMES);
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', Str::of($text)->ascii()->lower()->toString()));
    }
}
