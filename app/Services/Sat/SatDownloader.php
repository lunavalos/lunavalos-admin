<?php

namespace App\Services\Sat;

use App\Models\FiscalEntity;
use App\Models\SatDownloadRequest;
use App\Models\User;
use PhpCfdi\Credentials\Credential;
use PhpCfdi\SatWsDescargaMasiva\PackageReader\CfdiPackageReader;
use PhpCfdi\SatWsDescargaMasiva\RequestBuilder\FielRequestBuilder\Fiel;
use PhpCfdi\SatWsDescargaMasiva\RequestBuilder\FielRequestBuilder\FielRequestBuilder;
use PhpCfdi\SatWsDescargaMasiva\Service;
use PhpCfdi\SatWsDescargaMasiva\Services\Query\QueryParameters;
use PhpCfdi\SatWsDescargaMasiva\Shared\DateTime;
use PhpCfdi\SatWsDescargaMasiva\Shared\DateTimePeriod;
use PhpCfdi\SatWsDescargaMasiva\Shared\DocumentStatus;
use PhpCfdi\SatWsDescargaMasiva\Shared\DownloadType;
use PhpCfdi\SatWsDescargaMasiva\Shared\RequestType;
use PhpCfdi\SatWsDescargaMasiva\WebClient\GuzzleWebClient;

/**
 * Descarga masiva del SAT: trae las facturas que los proveedores le emitieron
 * a cada emisor, sin esperar a que las manden. Portado de macadam-sistema
 * (src/lib/sat-descarga.ts) con la librería original en PHP de phpcfdi.
 *
 * El SAT no contesta en el momento: se **solicita** un periodo, se
 * **verifica** cada tanto hasta que arma los paquetes y se **descargan**
 * (ZIP con los XML). Cada XML pasa por el importador, que descarta repetidos.
 */
class SatDownloader
{
    public const TIMEZONE = 'America/Mexico_City';
    /** Después de esto una solicitud que no termina se da por perdida. */
    public const MAX_HOURS = 72;
    /** Cuántos días hacia atrás pide la descarga automática. */
    public const AUTO_DAYS = 7;

    public function __construct(protected ReceivedInvoiceImporter $importer) {}

    /**
     * Valida la e.firma antes de guardarla: que sea FIEL (no CSD), que sea
     * del RFC del emisor, que la contraseña abra la llave y que esté vigente.
     *
     * @return array{certificate: string, private_key: string, valid_until: \DateTimeImmutable}
     */
    public static function validateFiel(FiscalEntity $entity, string $cer, string $key, string $password): array
    {
        try {
            $credential = Credential::create($cer, $key, $password);
        } catch (\Throwable $e) {
            throw new \DomainException('No se pudo abrir la e.firma: revisa que el .cer y el .key sean pareja y que la contraseña sea la correcta.');
        }
        if (! $credential->isFiel()) {
            throw new \DomainException('Ese certificado es un CSD (sello de facturas), no la e.firma. La descarga del SAT necesita la e.firma (FIEL).');
        }
        if (strtoupper($credential->rfc()) !== strtoupper($entity->rfc)) {
            throw new \DomainException("La e.firma es del RFC {$credential->rfc()}, no de {$entity->rfc}.");
        }
        $validUntil = $credential->certificate()->validToDateTime();
        if ($validUntil < new \DateTimeImmutable()) {
            throw new \DomainException('Esa e.firma ya venció (' . $validUntil->format('d/m/Y') . '). Renuévala en el SAT.');
        }

        return ['certificate' => base64_encode($cer), 'private_key' => base64_encode($key), 'valid_until' => $validUntil];
    }

    /**
     * Presenta la solicitud. El fin del periodo es "ahora" y no la medianoche:
     * el SAT rechaza para siempre un periodo idéntico pedido más de dos veces.
     */
    public function request(FiscalEntity $entity, \DateTimeInterface $from, ?\DateTimeInterface $to = null, ?User $user = null): SatDownloadRequest
    {
        $to ??= now()->subMinute();
        $request = SatDownloadRequest::create([
            'fiscal_entity_id' => $entity->id,
            'user_id'          => $user?->id,
            'period_start'     => $from,
            'period_end'       => $to,
            'status'           => 'pendiente',
        ]);

        try {
            $query = QueryParameters::create()
                ->withPeriod(DateTimePeriod::create(self::mexicoTime($from), self::mexicoTime($to)))
                ->withDownloadType(DownloadType::received())
                ->withRequestType(RequestType::xml())
                // El SAT ya no entrega XML recibidos cancelados: pedirlos hace fallar la solicitud.
                ->withDocumentStatus(DocumentStatus::active());

            $result = $this->service($entity)->query($query);
            if (! $result->getStatus()->isAccepted()) {
                return $this->finish($request, 'fallida', 'El SAT no aceptó la solicitud: ' . $result->getStatus()->getMessage());
            }
            $request->update(['request_id' => $result->getRequestId(), 'message' => 'Solicitud aceptada; el SAT está armando los paquetes.']);
        } catch (\Throwable $e) {
            return $this->finish($request, 'fallida', self::describe($e));
        }

        return $request;
    }

    /** Pregunta al SAT cómo va y, si ya terminó, baja e importa todos los paquetes. */
    public function check(SatDownloadRequest $request): SatDownloadRequest
    {
        if ($request->status !== 'pendiente' || ! $request->request_id) {
            return $request;
        }
        if ($request->created_at->lt(now()->subHours(self::MAX_HOURS))) {
            return $this->finish($request, 'fallida', 'El SAT no terminó la solicitud en ' . self::MAX_HOURS . ' horas.');
        }

        $entity = $request->fiscalEntity;
        try {
            $service = $this->service($entity);
            $verify = $service->verify($request->request_id);
            $request->update(['attempts' => $request->attempts + 1, 'checked_at' => now()]);

            if (! $verify->getStatus()->isAccepted()) {
                return $this->finish($request, 'fallida', 'El SAT rechazó la verificación: ' . $verify->getStatus()->getMessage());
            }
            $status = $verify->getStatusRequest();
            if ($status->isAccepted() || $status->isInProgress()) {
                $request->update(['message' => 'El SAT sigue armando los paquetes (' . $status->getMessage() . ').']);

                return $request;
            }
            if (! $status->isFinished()) {
                // 5004 "no se encontró información" llega como rechazada: es un periodo sin facturas.
                if ($verify->getCodeRequest()->getValue() === 5004) {
                    return $this->finish($request, 'vacia', 'No hay facturas recibidas en ese periodo.');
                }

                return $this->finish($request, 'fallida', "La solicitud terminó como {$status->getMessage()}: {$verify->getCodeRequest()->getMessage()}");
            }

            $packages = $verify->getPackagesIds();
            if (! $packages) {
                return $this->finish($request, 'vacia', 'No hay facturas recibidas en ese periodo.', ['packages' => []]);
            }

            $counts = ['cfdis' => 0, 'imported' => 0, 'repeated' => 0];
            foreach ($packages as $packageId) {
                $download = $service->download($packageId);
                if (! $download->getStatus()->isAccepted()) {
                    return $this->finish($request, 'fallida', "No se pudo bajar el paquete {$packageId}: {$download->getStatus()->getMessage()}", ['packages' => $packages] + $counts);
                }
                $reader = CfdiPackageReader::createFromContents($download->getPackageContent());
                foreach ($reader->cfdis() as $xml) {
                    $counts['cfdis']++;
                    $r = $this->importer->importXml($entity, $xml, 'sat', $request->id);
                    if ($r['result'] === 'created') {
                        $counts['imported']++;
                    } elseif ($r['result'] === 'repeated') {
                        $counts['repeated']++;
                    }
                }
            }

            return $this->finish($request, 'terminada', "Se bajaron {$counts['cfdis']} facturas: {$counts['imported']} nuevas, {$counts['repeated']} ya estaban.", ['packages' => $packages] + $counts);
        } catch (\Throwable $e) {
            // Un error de red no mata la solicitud: se vuelve a intentar en la próxima revisión.
            report($e);
            $request->update(['message' => self::describe($e), 'checked_at' => now()]);

            return $request;
        }
    }

    protected function service(FiscalEntity $entity): Service
    {
        if (! $entity->has_fiel) {
            throw new \DomainException("«{$entity->name}» no tiene e.firma cargada. Súbela en Bancos → Emisores.");
        }
        if ($entity->fiel_valid_until && $entity->fiel_valid_until->isPast()) {
            throw new \DomainException("La e.firma de «{$entity->name}» ya venció.");
        }
        $fiel = Fiel::create(base64_decode($entity->fiel_certificate), base64_decode($entity->fiel_private_key), $entity->fiel_password);
        if (! $fiel->isValid()) {
            throw new \DomainException("La e.firma de «{$entity->name}» no es válida o no está vigente.");
        }

        return new Service(new FielRequestBuilder($fiel), new GuzzleWebClient());
    }

    private function finish(SatDownloadRequest $request, string $status, string $message, array $extra = []): SatDownloadRequest
    {
        $request->update(['status' => $status, 'message' => $message, 'finished_at' => now(), 'checked_at' => now()] + $extra);

        return $request;
    }

    private static function mexicoTime(\DateTimeInterface $value): DateTime
    {
        return DateTime::create(\DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone(self::TIMEZONE)));
    }

    private static function describe(\Throwable $e): string
    {
        return $e instanceof \DomainException ? $e->getMessage() : 'Error al hablar con el SAT: ' . mb_substr($e->getMessage(), 0, 400);
    }
}
