<?php

namespace App\Services\Banking;

final class Text
{
    /** Sin acentos, sin espacios de más, en mayúsculas. */
    public static function normalize(?string $text): string
    {
        $text = (string) $text;
        $ascii = class_exists(\Normalizer::class)
            ? preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D))
            : iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $ascii)));
    }

    /** `1,234.56`, `$ 1,234.56`, `-1,234.56`, `(1,234.56)` → centavos con signo. */
    public static function cents(?string $amount): ?int
    {
        $amount = trim((string) $amount);
        if ($amount === '') {
            return null;
        }
        $negative = str_contains($amount, '-') || preg_match('/^\(.*\)$/', $amount);
        $clean = preg_replace('/[^\d.]/', '', $amount);
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }
        $value = (int) round(((float) $clean) * 100);

        return $negative ? -$value : $value;
    }

    public static function pesos(int $cents): string
    {
        return '$' . number_format($cents / 100, 2);
    }
}
