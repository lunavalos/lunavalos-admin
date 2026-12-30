<?php

namespace App\Actions\Invoices;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Facturama\CfdiTaxes;
use App\Services\Facturama\FacturamaClient;
use App\Support\Money\CurrencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Emite un CFDI 4.0 de Ingreso (PUE o PPD) a partir de un ClientPayment, con
 * Facturama Multiemisor: el emisor es una de las razones sociales propias
 * (fiscal_entities) y Facturama sella con el CSD que ese RFC subió.
 *
 *  - Emisor: el que se escoge al timbrar o, si no, el predeterminado del cliente.
 *  - Montos: el monto del pago es el **subtotal** (antes de IVA). Encima va
 *    IVA 16 % y, si el cliente es persona moral, las retenciones que tocan al
 *    régimen del emisor (ver CfdiTaxes).
 *  - Folio: consecutivo por emisor; la serie es la del emisor.
 *  - Moneda: los CFDI se emiten solo en MXN (config('currencies.cfdi_currency')).
 *
 * Persiste el resultado en `invoices` y guarda XML/PDF en el disco 'public'.
 */
class IssueInvoiceForPayment
{
    use Concerns\InteractsWithIssuer;

    public function __construct(
        protected FacturamaClient $facturama,
        protected CurrencyService $fx,
    ) {}

    public function __invoke(ClientPayment $payment, ?User $actor = null, ?FiscalEntity $issuer = null, string $paymentMethod = 'PUE'): Invoice
    {
        if (! in_array($paymentMethod, ['PUE', 'PPD'], true)) {
            throw new \DomainException('Método de pago inválido: PUE (una exhibición) o PPD (a crédito).');
        }
        // PPD es una factura a crédito: se cobra después y cada cobro lleva su
        // complemento de pago. Un pago que ya se cobró va en PUE.
        if ($paymentMethod === 'PPD' && $payment->status !== 'programado') {
            throw new \DomainException('Este pago ya se cobró: factúralo en una sola exhibición (PUE).');
        }

        if ($payment->status === 'cancelado') {
            throw new \DomainException('No se puede timbrar un pago cancelado.');
        }
        if (Invoice::where('client_payment_id', $payment->id)->where('status', 'issued')->exists()) {
            throw new \DomainException('Este pago ya tiene un CFDI emitido vigente.');
        }

        $cfdiCurrency = $this->fx->normalize((string) config('currencies.cfdi_currency', 'MXN'));
        $paymentCurrency = $this->fx->normalize($payment->currency ?: $cfdiCurrency);
        if ($paymentCurrency !== $cfdiCurrency) {
            throw new \DomainException(
                "No se emiten CFDI para pagos en {$paymentCurrency}. Facturama opera únicamente en {$cfdiCurrency}."
            );
        }

        $client = $payment->client;
        // A quién se factura: la razón social del pago si el cliente tiene
        // varias, si no, los datos fiscales del cliente.
        $receiver = self::receiverFor($payment);
        if ($payment->billing_profile_id && ! $payment->billingProfile?->is_active) {
            throw new \DomainException('La razón social de este pago está desactivada.');
        }
        if (! $client || ! $receiver['rfc'] || ! $receiver['tax_zip_code'] || ! $receiver['tax_regime']) {
            throw new \DomainException('El cliente no tiene datos fiscales completos (RFC, código postal, régimen).');
        }

        $issuer ??= $client->fiscalEntity;
        $this->ensureIssuerReady($issuer, $client);

        $result = DB::transaction(function () use ($payment, $client, $receiver, $issuer, $actor, $cfdiCurrency, $paymentMethod) {
            // Bloquear al emisor serializa los timbrados de ese RFC: dos a la
            // vez no pueden tomar el mismo folio.
            FiscalEntity::whereKey($issuer->id)->lockForUpdate()->first();
            $folio = $this->nextFolio($issuer);

            $taxes = CfdiTaxes::compute((int) round((float) $payment->amount * 100), $issuer->tax_regime, CfdiTaxes::isMoralRfc($receiver['rfc']));
            $payload = $this->buildPayload($payment, $receiver, $issuer, $taxes, $folio, $cfdiCurrency, $paymentMethod);

            $base = [
                'client_id'         => $client->id,
                'contract_id'       => $payment->contract_id,
                'fiscal_entity_id'  => $issuer->id,
                'client_payment_id' => $payment->id,
                'issued_by_user_id' => $actor?->id,
                'cfdi_type'         => 'I',
                'payment_method'    => $paymentMethod,
                'payment_form'      => $payload['PaymentForm'],
                'cfdi_use'          => $payload['Receiver']['CfdiUse'],
                'currency'          => $cfdiCurrency,
                'exchange_rate'     => 1,
                'subtotal'          => $taxes['subtotal'] / 100,
                'discount'          => 0,
                'taxes'             => $taxes['iva'] / 100,
                'retentions'        => ($taxes['isr_retention'] + $taxes['iva_retention']) / 100,
                'total'             => $taxes['total'] / 100,
                'request_snapshot'  => $payload,
            ];

            try {
                $response = $this->facturama->issueCfdiLite($payload);
            } catch (\Throwable $e) {
                // El intento fallido se registra igual (no consume folio).
                Invoice::create($base + [
                    'series'        => $payload['Serie'] ?? null,
                    'folio'         => $payload['Folio'],
                    'status'        => 'error',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                ]);

                return $e;
            }

            $facturamaId = $response['Id'] ?? null;
            $uuid = $response['Complement']['TaxStamp']['Uuid'] ?? ($response['Uuid'] ?? null);

            [$xmlPath, $pdfPath] = $facturamaId ? $this->storeFiles($facturamaId, $client) : [null, null];

            $invoice = Invoice::create($base + [
                'facturama_id'      => $facturamaId,
                'uuid'              => $uuid ? strtoupper($uuid) : null,
                'series'            => $response['Serie'] ?? ($payload['Serie'] ?? null),
                'folio'             => $response['Folio'] ?? $payload['Folio'],
                'total'             => $response['Total'] ?? $base['total'],
                'status'            => 'issued',
                'issued_at'         => now(),
                'xml_path'          => $xmlPath,
                'pdf_path'          => $pdfPath,
                'response_snapshot' => $response,
            ]);

            // Programado → facturado (por adelantado: falta el cobro).
            // Registrado (ya cobrado) → conciliado (CFDI + cobro), igual que
            // cuando se registra el cobro de uno facturado por adelantado.
            $payment->update(['status' => $payment->status === 'programado' ? 'facturado' : 'conciliado']);

            return $invoice;
        });

        if ($result instanceof \Throwable) {
            throw new \DomainException($result->getMessage(), 0, $result);
        }

        return $result;
    }

    protected function nextFolio(FiscalEntity $issuer): int
    {
        $last = Invoice::where('fiscal_entity_id', $issuer->id)
            ->where('status', '!=', 'error')
            ->pluck('folio')
            ->map(fn ($f) => (int) preg_replace('/\D/', '', (string) $f))
            ->max();

        return ((int) $last) + 1;
    }

    /**
     * Los datos fiscales del receptor del CFDI.
     *
     * @return array{rfc:?string, name:?string, cfdi_use:?string, tax_regime:?string, tax_zip_code:?string}
     */
    public static function receiverFor(ClientPayment $payment): array
    {
        $profile = $payment->billingProfile;
        $client = $payment->client;

        return $profile ? [
            'rfc' => $profile->rfc, 'name' => $profile->legal_name, 'cfdi_use' => $profile->cfdi_use,
            'tax_regime' => $profile->tax_regime, 'tax_zip_code' => $profile->tax_zip_code,
        ] : [
            'rfc' => $client?->rfc, 'name' => $client?->legal_name ?: $client?->business_name, 'cfdi_use' => $client?->cfdi_use,
            'tax_regime' => $client?->tax_regime, 'tax_zip_code' => $client?->tax_zip_code,
        ];
    }

    protected function buildPayload(ClientPayment $payment, array $receiver, FiscalEntity $issuer, array $taxes, int $folio, string $currency, string $paymentMethod = 'PUE'): array
    {
        $defaults = config('facturama.defaults');
        $pesos = fn (int $cents) => round($cents / 100, 2);
        $subtotal = $pesos($taxes['subtotal']);

        $itemTaxes = [[
            'Name' => 'IVA', 'Base' => $subtotal, 'Rate' => CfdiTaxes::IVA_RATE, 'Total' => $pesos($taxes['iva']), 'IsRetention' => false,
        ]];
        if ($taxes['isr_retention'] > 0) {
            $itemTaxes[] = ['Name' => 'ISR', 'Base' => $subtotal, 'Rate' => $taxes['isr_rate'], 'Total' => $pesos($taxes['isr_retention']), 'IsRetention' => true];
        }
        if ($taxes['iva_retention'] > 0) {
            $itemTaxes[] = ['Name' => 'IVA', 'Base' => $subtotal, 'Rate' => CfdiTaxes::IVA_RETENTION_RATE, 'Total' => $pesos($taxes['iva_retention']), 'IsRetention' => true];
        }

        return array_filter([
            'NameId'          => '1',       // Factura
            'CfdiType'        => 'I',       // Ingreso
            'Serie'           => $issuer->invoice_series ?: null,
            'Folio'           => (string) $folio,
            'Currency'        => $currency,
            'ExpeditionPlace' => $issuer->tax_zip_code,
            'Exportation'     => '01',
            'PaymentMethod'   => $paymentMethod,
            // PPD aún no se paga: la forma de pago es "99 Por definir" y la
            // real va en cada complemento.
            'PaymentForm'     => $paymentMethod === 'PPD' ? '99' : $this->mapPaymentForm($payment->payment_method),

            'Issuer' => [
                'Rfc'          => strtoupper($issuer->rfc),
                'Name'         => CfdiTaxes::fiscalName($issuer->legal_name, $issuer->rfc),
                'FiscalRegime' => $issuer->tax_regime,
            ],

            'Receiver' => [
                'Rfc'          => strtoupper(trim($receiver['rfc'])),
                'Name'         => CfdiTaxes::fiscalName($receiver['name'], $receiver['rfc']),
                'CfdiUse'      => $receiver['cfdi_use'] ?: 'G03',
                'FiscalRegime' => (string) $receiver['tax_regime'],
                'TaxZipCode'   => $receiver['tax_zip_code'],
            ],

            'Items' => [[
                'ProductCode'          => $defaults['product_code'],
                'IdentificationNumber' => substr('PAY-' . $payment->id, 0, 100),
                'Description'          => $payment->concept ?: 'Servicios',
                'Unit'                 => $defaults['unit'],
                'UnitCode'             => $defaults['unit_code'],
                'UnitPrice'            => $subtotal,
                'Quantity'             => 1,
                'Subtotal'             => $subtotal,
                'TaxObject'            => '02',
                'Taxes'                => $itemTaxes,
                // Facturama: Subtotal − descuento + trasladados − retenidos.
                'Total'                => $pesos($taxes['total']),
            ]],
        ], fn ($v) => $v !== null);
    }
}
