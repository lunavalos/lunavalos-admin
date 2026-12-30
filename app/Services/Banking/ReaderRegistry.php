<?php

namespace App\Services\Banking;

use App\Services\Banking\Readers\BanamexPdfReader;
use App\Services\Banking\Readers\CsvTemplateReader;
use App\Services\Banking\Readers\StatementReader;

/**
 * Los lectores de estado de cuenta que el sistema conoce. Agregar un banco es
 * escribir una clase que cumpla StatementReader y ponerla en `readers()`.
 *
 * El lector se escoge por el banco de la cuenta, no adivinando el archivo:
 * adivinar funciona hasta que los movimientos de un banco entran a la cuenta
 * del otro.
 */
final class ReaderRegistry
{
    /** @return StatementReader[] */
    public static function readers(): array
    {
        return [new BanamexPdfReader()];
    }

    public static function template(): StatementReader
    {
        return new CsvTemplateReader();
    }

    public static function banks(): array
    {
        return array_values(array_unique(array_map(fn ($r) => $r->bank(), self::readers())));
    }

    public static function for(string $bank, string $fileName): StatementReader
    {
        $extension = strtolower('.' . pathinfo($fileName, PATHINFO_EXTENSION));
        if ($extension === '.csv') {
            return self::template();
        }

        $wanted = self::letters($bank);
        $ofBank = array_filter(self::readers(), fn (StatementReader $r) => in_array($wanted, array_map(
            [self::class, 'letters'], [$r->bank(), ...$r->aliases()],
        ), true));

        if (! $ofBank) {
            throw new UnsupportedFormat("Todavía no hay lector para {$bank} (hay para: " . implode(', ', self::banks()) . '). Mientras, usa la plantilla CSV.');
        }

        foreach ($ofBank as $reader) {
            if (in_array($extension, $reader->extensions(), true)) {
                return $reader;
            }
        }

        $accepted = implode(', ', array_unique(array_merge(...array_map(fn ($r) => $r->extensions(), $ofBank))));
        throw new UnsupportedFormat("De {$bank} se puede leer {$accepted} (o la plantilla .csv), y este archivo es {$extension}.");
    }

    private static function letters(string $bank): string
    {
        return preg_replace('/[^A-Z]/', '', Text::normalize($bank));
    }
}
