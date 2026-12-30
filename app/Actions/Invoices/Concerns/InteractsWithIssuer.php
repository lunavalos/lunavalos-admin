<?php

namespace App\Actions\Invoices\Concerns;

use App\Models\Client;
use App\Models\FiscalEntity;
use Illuminate\Support\Facades\Storage;

/**
 * Lo que comparten la factura y el complemento de pago al timbrar con un
 * emisor propio: que esté listo, dónde quedan sus archivos y la forma de pago.
 * Requiere `$this->facturama` (FacturamaClient).
 */
trait InteractsWithIssuer
{
    /** Por qué no se puede timbrar con este emisor, dicho de forma que se sepa qué corregir. */
    protected function ensureIssuerReady(?FiscalEntity $issuer, Client $client): void
    {
        if (! $issuer) {
            throw new \DomainException("«{$client->business_name}» no tiene emisor asignado: escoge con qué RFC facturar o asígnaselo en los datos fiscales del cliente.");
        }
        if (! $issuer->is_active) {
            throw new \DomainException("El emisor «{$issuer->name}» está desactivado.");
        }
        if (! $issuer->tax_zip_code) {
            throw new \DomainException("Falta el código postal fiscal del emisor «{$issuer->name}» (es el lugar de expedición). Captúralo en Bancos → Emisores.");
        }
        if (! $issuer->csd_uploaded_at) {
            throw new \DomainException("El emisor «{$issuer->name}» todavía no sube su CSD a Facturama. Súbelo en Bancos → Emisores.");
        }
    }

    /** @return array{0:?string,1:?string} */
    protected function storeFiles(string $facturamaId, Client $client): array
    {
        try {
            $dir = "invoices/{$client->id}";
            Storage::disk('public')->put("{$dir}/{$facturamaId}.xml", $this->facturama->downloadLite($facturamaId, 'xml'));
            Storage::disk('public')->put("{$dir}/{$facturamaId}.pdf", $this->facturama->downloadLite($facturamaId, 'pdf'));

            return ["{$dir}/{$facturamaId}.xml", "{$dir}/{$facturamaId}.pdf"];
        } catch (\Throwable $e) {
            // No abortamos si solo falla la descarga; queda el id de Facturama.
            report($e);

            return [null, null];
        }
    }

    /** Nuestros métodos internos al catálogo SAT c_FormaPago. */
    protected function mapPaymentForm(?string $method): string
    {
        return match ($method) {
            'efectivo'      => '01',
            'cheque'        => '02',
            'transferencia' => '03',
            'tarjeta'       => '04',
            default         => '03',
        };
    }
}
