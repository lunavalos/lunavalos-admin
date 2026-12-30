<?php

namespace App\Services\Facturama;

/**
 * Los impuestos de una factura de servicios, según quién emite y quién recibe.
 *
 * El monto de cobranza es el subtotal (antes de IVA). Encima va IVA 16 %, y
 * cuando el cliente es persona moral retiene, según el régimen del emisor:
 *
 *   626 RESICO ............................ ISR 1.25 %
 *   612 PF con actividad empresarial ...... ISR 10 % y 2/3 del IVA (10.6667 %)
 *   601 persona moral ..................... nada
 *
 * Es la misma cuenta con la que la conciliación espera el depósito en el
 * banco (PaymentMatcher), para que lo timbrado y lo cobrado no diverjan.
 * Todo en centavos.
 */
final class CfdiTaxes
{
    public const IVA_RATE = 0.16;
    public const ISR_RESICO_RATE = 0.0125;
    public const ISR_PF_RATE = 0.10;
    /** 2/3 de 16 %, con los seis decimales que acepta el SAT. */
    public const IVA_RETENTION_RATE = 0.106667;

    /**
     * @return array{subtotal:int, iva:int, isr_retention:int, iva_retention:int, isr_rate:float, total:int}
     */
    public static function compute(int $subtotalCents, ?string $issuerRegime, bool $receiverIsMoral): array
    {
        $iva = (int) round($subtotalCents * self::IVA_RATE);
        $isrRate = 0.0;
        $ivaRetention = 0;

        if ($receiverIsMoral && $issuerRegime === '626') {
            $isrRate = self::ISR_RESICO_RATE;
        } elseif ($receiverIsMoral && $issuerRegime === '612') {
            $isrRate = self::ISR_PF_RATE;
            $ivaRetention = (int) round($subtotalCents * self::IVA_RETENTION_RATE);
        }
        $isr = (int) round($subtotalCents * $isrRate);

        return [
            'subtotal'      => $subtotalCents,
            'iva'           => $iva,
            'isr_retention' => $isr,
            'iva_retention' => $ivaRetention,
            'isr_rate'      => $isrRate,
            'total'         => $subtotalCents + $iva - $isr - $ivaRetention,
        ];
    }

    /** RFC de 12 caracteres: persona moral. */
    public static function isMoralRfc(?string $rfc): bool
    {
        return strlen(trim((string) $rfc)) === 12;
    }

    /**
     * El nombre como lo compara el SAT en CFDI 4.0: mayúsculas, un solo
     * espacio y, en personas morales, sin el régimen societario ("SA DE CV").
     */
    public static function fiscalName(?string $name, ?string $rfc): string
    {
        $n = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $name)));
        if (self::isMoralRfc($rfc)) {
            $n = preg_replace('/[\s,]+(S\.?\s*A\.?\s*P\.?\s*I\.?|S\.?\s*A\.?\s*[SB]\.?|S\.?\s*A\.?|S\.?\s*DE\s+R\.?\s*L\.?|S\.?\s*EN\s+C\.?(\s*POR\s+A\.?)?|S\.?\s*C\.?\s*[PL]?\.?|A\.?\s*C\.?|I\.?\s*A\.?\s*P\.?)(\s+DE\s+C\.?\s*V\.?)?\s*$/u', '', $n);
            $n = rtrim($n, " ,");
        }

        return $n;
    }
}
