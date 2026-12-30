<?php

namespace App\Services\Sat;

use App\Models\FiscalEntity;
use App\Models\ReceivedInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Entrada de las facturas de proveedores, vengan del SAT o de un XML/ZIP
 * subido. Descarta los repetidos por UUID, así que importar dos veces lo
 * mismo no duplica nada. El XML se guarda en el disco privado.
 */
class ReceivedInvoiceImporter
{
    /** @return array{result: 'created'|'repeated'|'skipped', reason?: string, invoice?: ReceivedInvoice} */
    public function importXml(FiscalEntity $entity, string $xml, string $source, ?int $requestId = null): array
    {
        try {
            $cfdi = CfdiReader::read($xml);
        } catch (InvalidCfdi $e) {
            return ['result' => 'skipped', 'reason' => $e->getMessage()];
        }

        $rfc = strtoupper($entity->rfc);
        if ($cfdi['receiver_rfc'] !== $rfc) {
            return ['result' => 'skipped', 'reason' => $cfdi['issuer_rfc'] === $rfc
                ? "{$cfdi['uuid']}: es una factura que emitió {$entity->name}, no una recibida."
                : "{$cfdi['uuid']}: va dirigida al RFC {$cfdi['receiver_rfc']}, no a {$entity->rfc}."];
        }
        if (in_array($cfdi['cfdi_type'], ['N', 'T'], true)) {
            return ['result' => 'skipped', 'reason' => "{$cfdi['uuid']}: " . ($cfdi['cfdi_type'] === 'N' ? 'nómina' : 'traslado') . ', no es una compra.'];
        }

        if ($existing = ReceivedInvoice::where('uuid', $cfdi['uuid'])->first()) {
            return ['result' => 'repeated', 'invoice' => $existing];
        }

        $path = "received-invoices/{$entity->id}/{$cfdi['uuid']}.xml";
        Storage::disk('local')->put($path, $xml);

        $invoice = ReceivedInvoice::create([
            ...$cfdi,
            'fiscal_entity_id'        => $entity->id,
            'sat_download_request_id' => $requestId,
            'issued_at'               => Carbon::parse($cfdi['issued_at'], 'America/Mexico_City'),
            'source'                  => $source,
            'xml_path'                => $path,
            'issuer_name'             => $cfdi['issuer_name'] ? mb_substr($cfdi['issuer_name'], 0, 250) : null,
            // Un complemento de pago no es un gasto: no se liga a un retiro.
            'match_status'            => $cfdi['cfdi_type'] === 'P' ? 'sin_pago' : 'pendiente',
        ]);

        return ['result' => 'created', 'invoice' => $invoice];
    }

    /**
     * Un .xml suelto o un .zip con varios (como los entrega el portal del SAT).
     *
     * @return array{created:int, repeated:int, skipped:int, reasons:string[]}
     */
    public function importFile(FiscalEntity $entity, string $path, string $name): array
    {
        $summary = ['created' => 0, 'repeated' => 0, 'skipped' => 0, 'reasons' => []];
        $add = function (array $r) use (&$summary) {
            $summary[$r['result']]++;
            if (isset($r['reason']) && count($summary['reasons']) < 20) {
                $summary['reasons'][] = $r['reason'];
            }
        };

        if (str_ends_with(strtolower($name), '.zip')) {
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                throw new InvalidCfdi('No se pudo abrir el ZIP.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (str_ends_with(strtolower($entry), '.xml') && ! str_contains($entry, '__MACOSX')) {
                    $add($this->importXml($entity, (string) $zip->getFromIndex($i), 'xml'));
                }
            }
            $zip->close();
        } else {
            $add($this->importXml($entity, (string) file_get_contents($path), 'xml'));
        }

        return $summary;
    }
}
