<?php

namespace App\Services\Banking;

/**
 * Quién está del otro lado de un movimiento bancario, según lo dice el banco.
 *
 * Banamex, en un SPEI recibido:
 *   `PAGO RECIBIDO DE BANORTE POR ORDEN DE NOMBRE DEL CLIENTE CTA.ORDENANTE 0720… REF.0260806 …`
 * y en uno enviado:
 *   `PAGO INTERBANCARIO A NU MEXICO AL BENEF. NOMBRE … CTA.BENEFICIARIO 6380…`
 *
 * La cuenta (CLABE) es la llave más confiable: el nombre lo teclea quien
 * transfiere, la cuenta no.
 */
final class Counterparty
{
    private const RFC = '/\b([A-ZÑ&]{3,4}\d{6}[A-Z\d]{3})\b/';
    /** RFC genéricos del SAT: no identifican a nadie. */
    private const GENERIC_RFCS = ['XEXX010101000', 'XAXX010101000'];

    private const NAME_STARTS = ['POR ORDEN DE', 'AL BENEF.', 'AL BENEF', 'ORDENANTE:', 'BENEFICIARIO:'];
    private const NAME_ENDS = ['CTA.ORDENANTE', 'CTA. ORDENANTE', 'CTA.BENEFICIARIO', 'CTA ORDENANTE', '(DATO NO VERIFICADO', 'CUENTA ORDENANTE', 'CUENTA BENEFICIARIO', ' REF.', ' REF ', 'RASTREO', ' RFC', 'CLAVE '];

    /** @return array{name:?string,account:?string,rfc:?string} */
    public static function extract(string $description): array
    {
        $plain = Text::normalize($description);

        return [
            'name'    => self::name($plain),
            'account' => self::account($plain),
            'rfc'     => self::rfc($plain),
        ];
    }

    private static function name(string $plain): ?string
    {
        foreach (self::NAME_STARTS as $start) {
            $pos = strpos($plain, $start);
            if ($pos === false) {
                continue;
            }
            $rest = substr($plain, $pos + strlen($start));
            $cut = strlen($rest);
            foreach (self::NAME_ENDS as $end) {
                $p = strpos($rest, $end);
                if ($p !== false && $p < $cut) {
                    $cut = $p;
                }
            }
            // Banamex escribe "APELLIDO,NOMBRE/APELLIDO" en los beneficiarios.
            $name = trim(preg_replace('/[,\/]+/', ' ', substr($rest, 0, $cut)));
            $name = trim(preg_replace('/\s+/', ' ', $name), " .,-");

            return $name !== '' ? mb_substr($name, 0, 250) : null;
        }

        return null;
    }

    private static function account(string $plain): ?string
    {
        if (preg_match('/CTA\.? ?(?:ORDENANTE|BENEFICIARIO):? ?(\d{10,18})/', $plain, $m)) {
            return $m[1];
        }
        if (preg_match('/CUENTA (?:ORDENANTE|BENEFICIARIO):? ?(\d{10,18})/', $plain, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function rfc(string $plain): ?string
    {
        if (! preg_match('/RFC[^A-Z0-9]{0,15}([A-ZÑ&]{3,4} ?\d{6} ?[A-Z\d]{3})\b/', $plain, $m)
            && ! preg_match(self::RFC, $plain, $m)) {
            return null;
        }
        $rfc = str_replace(' ', '', $m[1]);

        return in_array($rfc, self::GENERIC_RFCS, true) ? null : $rfc;
    }
}
