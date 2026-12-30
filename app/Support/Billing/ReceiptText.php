<?php

namespace App\Support\Billing;

use App\Models\ClientPayment;
use Illuminate\Support\Carbon;

/**
 * Lo que dice el recibo de un pago, por omisión, según su tipo. Quien lo
 * envía puede corregir el título y la descripción antes de mandarlo.
 *
 * Los pagos de Cobranza guardan el tipo en español (`mensualidad`,
 * `anticipo`…) y las renovaciones en inglés (`monthly`, `annual`…): aquí se
 * entienden los dos. Antes el recibo solo reconocía `monthly`, así que una
 * mensualidad salía como «Renovación de Cuenta / Servicios Anuales».
 */
final class ReceiptText
{
    /** Tipo de pago → [etiqueta de la columna, título del concepto]. */
    private const TYPES = [
        'mensualidad' => ['Mensual', 'Cuota de servicio mensual'],
        'monthly'     => ['Mensual', 'Cuota de servicio mensual'],
        'anticipo'    => ['Anticipo', 'Anticipo'],
        'pago_unico'  => ['Pago único', 'Pago único'],
        'one_time'    => ['Pago único', 'Pago único'],
        'ajuste'      => ['Ajuste', 'Ajuste'],
        'reembolso'   => ['Reembolso', 'Reembolso'],
        'annual'      => ['Anual', 'Renovación anual de servicios'],
        'anual'       => ['Anual', 'Renovación anual de servicios'],
        'renewable'   => ['Renovación', 'Renovación de servicios'],
    ];

    public static function typeLabel(?string $type): string
    {
        return self::TYPES[$type][0] ?? ($type ? ucfirst(str_replace('_', ' ', $type)) : 'Único');
    }

    public static function defaultTitle(?string $type): string
    {
        return self::TYPES[$type][1] ?? 'Pago de servicios';
    }

    /** Monthly vs. anual según el tipo, para el texto de los correos. */
    public static function isMonthly(?string $type): bool
    {
        return in_array($type, ['mensualidad', 'monthly'], true);
    }

    /**
     * @return array{doc_title:string, title:string, description:string}
     */
    public static function forPayment(ClientPayment $payment): array
    {
        $date = Carbon::parse($payment->due_date ?? $payment->paid_at ?? now());
        $lines = array_filter([
            $payment->concept,
            self::isMonthly($payment->type) ? 'Correspondiente a ' . $date->locale('es')->translatedFormat('F \d\e Y') : null,
            $payment->contract?->contract_number ? 'Contrato ' . $payment->contract->contract_number : null,
        ]);

        return [
            // Mientras no se cobra es una solicitud; ya cobrado, un recibo.
            'doc_title'   => in_array($payment->status, ['programado', 'facturado'], true) ? 'SOLICITUD DE PAGO' : 'RECIBO DE PAGO',
            'title'       => self::defaultTitle($payment->type),
            'description' => implode("\n", $lines),
        ];
    }
}
