<?php

namespace App\Services\Facturama;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Wrapper HTTP para la API de Facturama.
 *
 * Multiemisor (`api-lite`) — cada CFDI trae su emisor y Facturama sella con el
 * CSD que ese RFC subió. Es la modalidad con la que se timbra:
 *  - POST   /api-lite/csds                 Subir CSD (PUT /api-lite/csds/{rfc} para reemplazar)
 *  - GET    /api-lite/csds                 RFCs con CSD cargado
 *  - POST   /api-lite/3/cfdis              Emisión CFDI 4.0
 *  - GET    /cfdi/{xml|pdf}/issuedLite/{id}
 *  - DELETE /api-lite/cfdis/{id}?motive=02 Cancelación
 *
 * Emisor único (API Web), solo para las facturas que se timbraron antes del
 * multiemisor:
 *  - GET /cfdi/{xml|pdf}/issued/{id}, DELETE /cfdi/{id}?type=issued
 *
 * Docs: https://apisandbox.facturama.mx/Guides
 */
class FacturamaClient
{
    /**
     * Pistas para los rechazos más comunes del PAC, por texto del mensaje.
     * Las mismas que se juntaron en macadam-sistema (src/lib/facturama.ts).
     */
    private const HINTS = [
        '/c[oó]digo postal|DomicilioFiscalReceptor|TaxZipCode/iu' => 'El código postal fiscal del cliente no coincide con el del SAT: debe ser el de su constancia de situación fiscal.',
        '/r[eé]gimen fiscal|RegimenFiscalReceptor/iu'            => 'El régimen fiscal del cliente no coincide con el registrado en el SAT. Revisa su constancia.',
        '/nombre del emisor|Emisor.*Nombre/iu'                   => 'El nombre del emisor no coincide con su RFC en el SAT: debe ser exactamente el de su constancia (sin "SA de CV").',
        '/rfc del emisor|Emisor.*Rfc/iu'                          => 'El RFC del emisor no tiene CSD cargado en Facturama o no coincide con él.',
        '/nombre.*receptor|Receptor.*Nombre/iu'                  => 'La razón social del cliente debe ser exactamente la de su constancia: sin "SA de CV".',
        '/uso (del |de )?cfdi|UsoCFDI/iu'                         => 'El uso de CFDI no corresponde al régimen del cliente. Cámbialo en sus datos fiscales.',
        '/certificado|CSD|sello/iu'                               => 'El CSD del emisor no está cargado en Facturama o ya venció. Súbelo en Bancos → Emisores.',
        '/rfc.*receptor|receptor.*rfc|lista de RFC|l_RFC/iu'      => 'El RFC del cliente no está en la lista del SAT o tiene un error.',
    ];

    public function __construct(
        protected ?string $baseUrl = null,
        protected ?string $user    = null,
        protected ?string $password = null,
        protected int $timeout = 30,
    ) {
        $this->baseUrl  = rtrim($baseUrl  ?? (string) config('facturama.base_url'), '/');
        $this->user     = $user     ?? config('facturama.api_user');
        $this->password = $password ?? config('facturama.api_password');
        $this->timeout  = $timeout  ?: (int) config('facturama.timeout', 30);
    }

    public function isConfigured(): bool
    {
        return $this->user && $this->password && $this->baseUrl;
    }

    protected function http(?int $timeout = null): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new \RuntimeException('Facturama no está configurado (revisa FACTURAMA_API_USER/PASSWORD).');
        }

        return Http::withBasicAuth($this->user, $this->password)
            ->acceptJson()
            ->timeout($timeout ?? $this->timeout)
            ->baseUrl($this->baseUrl);
    }

    // --- Multiemisor ------------------------------------------------------

    /** Sube el CSD de un RFC; si ya tenía uno, lo reemplaza. */
    public function uploadCsd(string $rfc, string $cer, string $key, string $password): void
    {
        $body = [
            'Rfc'                => strtoupper($rfc),
            'Certificate'        => base64_encode($cer),
            'PrivateKey'         => base64_encode($key),
            'PrivateKeyPassword' => $password,
        ];

        $response = $this->http()->post('/api-lite/csds', $body);
        if ($response->status() === 400 && preg_match('/exist/i', $response->body())) {
            $response = $this->http()->put('/api-lite/csds/' . rawurlencode(strtoupper($rfc)), $body);
        }
        $this->ensureOk($response, 'Facturama no aceptó el CSD');
    }

    /** RFCs con CSD en la cuenta. También sirve para probar la conexión. @return string[] */
    public function csdRfcs(int $timeout = 10): array
    {
        $response = $this->http($timeout)->get('/api-lite/csds');
        $this->ensureOk($response, 'No se pudo consultar los CSD');

        return collect($response->json() ?: [])
            ->map(fn ($c) => strtoupper((string) ($c['Rfc'] ?? '')))
            ->filter()
            ->values()
            ->all();
    }

    public function issueCfdiLite(array $payload): array
    {
        $response = $this->http(60)->post('/api-lite/3/cfdis', $payload);
        $this->ensureOk($response, 'No se pudo timbrar el CFDI');

        return $response->json();
    }

    public function cancelCfdiLite(string $id, string $motive = '02', ?string $substitution = null): array
    {
        $query = http_build_query(array_filter(['motive' => $motive, 'uuidReplacement' => $substitution]));
        $response = $this->http()->delete('/api-lite/cfdis/' . rawurlencode($id) . "?{$query}");
        $this->ensureOk($response, 'No se pudo cancelar el CFDI');

        return $response->json() ?? [];
    }

    /** @param  'xml'|'pdf'  $format */
    public function downloadLite(string $id, string $format): string
    {
        $response = $this->http()->get("/cfdi/{$format}/issuedLite/" . rawurlencode($id));
        $this->ensureOk($response, 'No se pudo descargar el ' . strtoupper($format));

        return base64_decode($response->json('Content') ?? '');
    }

    // --- Emisor único (legado) ------------------------------------------

    public function issueCfdi(array $payload): array
    {
        $response = $this->http()->post('/3/cfdis', $payload);
        $this->ensureOk($response, 'No se pudo timbrar el CFDI');
        return $response->json();
    }

    public function getCfdi(string $id): array
    {
        $response = $this->http()->get("/cfdi/{$id}");
        $this->ensureOk($response, 'No se pudo consultar el CFDI');
        return $response->json();
    }

    public function downloadXml(string $id): string
    {
        $response = $this->http()->get("/cfdi/xml/issued/{$id}");
        $this->ensureOk($response, 'No se pudo descargar el XML');
        return base64_decode($response->json('Content') ?? '');
    }

    public function downloadPdf(string $id): string
    {
        $response = $this->http()->get("/cfdi/pdf/issued/{$id}");
        $this->ensureOk($response, 'No se pudo descargar el PDF');
        return base64_decode($response->json('Content') ?? '');
    }

    public function cancelCfdi(string $id, string $motive = '02', ?string $substitution = null): array
    {
        $query = http_build_query(array_filter([
            'type'   => 'issued',
            'motive' => $motive,
            'uuidReplacement' => $substitution,
        ]));

        $response = $this->http()->delete("/cfdi/{$id}?{$query}");
        $this->ensureOk($response, 'No se pudo cancelar el CFDI');
        return $response->json();
    }

    // --- Errores ----------------------------------------------------------

    protected function ensureOk(Response $response, string $message): void
    {
        if ($response->successful()) {
            return;
        }
        if ($response->status() === 401) {
            throw new \RuntimeException('Facturama rechazó el usuario y contraseña configurados (FACTURAMA_API_USER/PASSWORD).');
        }

        $detail = self::messageOf($response);
        $hint = self::hintFor($detail);

        throw new \RuntimeException("{$message}: {$detail}" . ($hint ? " — {$hint}" : ''));
    }

    /** Junta el `Message` y el `ModelState` que devuelve la API en un solo texto. */
    public static function messageOf(Response $response): string
    {
        $data = $response->json();
        if (is_array($data)) {
            $parts = array_filter([$data['Message'] ?? $data['message'] ?? null]);
            foreach (($data['ModelState'] ?? []) as $errors) {
                array_push($parts, ...(array) $errors);
            }
            if ($parts) {
                return mb_substr(implode(' ', $parts), 0, 800);
            }
        }
        $body = trim($response->body());

        return $body !== '' ? mb_substr($body, 0, 800) : "Facturama contestó {$response->status()}.";
    }

    public static function hintFor(string $message): ?string
    {
        foreach (self::HINTS as $pattern => $hint) {
            if (preg_match($pattern, $message)) {
                return $hint;
            }
        }

        return null;
    }
}
