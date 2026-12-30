<?php

namespace App\Support\Billing;

use App\Models\ClientPayment;

/**
 * El PDF de solicitud de pago / recibo de un ClientPayment. El título y la
 * descripción del concepto salen del tipo de pago (ReceiptText) salvo que
 * quien lo envía los haya corregido.
 */
final class PaymentReceiptPdf
{
    public static function data(ClientPayment $payment, ?string $title = null, ?string $description = null): array
    {
        $payment->loadMissing('client', 'contract', 'billingProfile');
        $client = $payment->client;
        $client->next_renewal_date = $payment->due_date ?? $payment->paid_at ?? now()->toDateString();
        $defaults = ReceiptText::forPayment($payment);

        return [
            'client'              => $client,
            'doc_title'           => $defaults['doc_title'],
            'concept_title'       => trim((string) $title) !== '' ? trim($title) : $defaults['title'],
            'concept_description' => $description !== null ? trim($description) : $defaults['description'],
            'service_name'        => $payment->concept ?: ('Pago contrato ' . ($payment->contract?->contract_number ?? '')),
            'amount'              => (float) $payment->amount,
            'billing_type'        => $payment->type,
            'service_description' => $payment->reference ? 'Referencia: ' . $payment->reference : null,
            'currency'            => strtoupper($payment->currency ?: ($client->currency ?? config('currencies.default', 'MXN'))),
        ];
    }

    public static function render(ClientPayment $payment, ?string $title = null, ?string $description = null): \Barryvdh\DomPDF\PDF
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.receipt', self::data($payment, $title, $description))
            ->setPaper('letter', 'portrait');
    }

    public static function filename(ClientPayment $payment): string
    {
        $slug = \Illuminate\Support\Str::slug($payment->billingProfile?->name ?? $payment->client?->business_name ?? 'cliente');

        return "recibo-{$slug}-{$payment->id}.pdf";
    }
}
