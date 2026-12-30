<?php

namespace App\Actions\Invoices;

use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Models\PaymentComplement;
use App\Models\User;
use App\Services\Facturama\CfdiTaxes;
use App\Services\Facturama\FacturamaClient;
use Illuminate\Support\Facades\DB;

/**
 * Emite el complemento de pago (CFDI tipo P, Pagos 2.0) de un cobro sobre una
 * factura a crédito (PPD), con Facturama Multiemisor. Portado de
 * macadam-sistema (src/lib/cfdi/armar.ts: calcularRep / armarRep).
 *
 *  - Parcialidad: cuántos complementos vigentes ya tiene la factura, más uno.
 *  - Saldo anterior: total de la factura menos lo ya cubierto por ellos.
 *  - Impuestos del documento relacionado: los de la factura, en proporción a
 *    lo pagado, trasladados y retenidos.
 *  - Folio consecutivo por emisor en su propia serie ("P", o la del emisor + "P").
 */
class IssuePaymentComplement
{
    use Concerns\InteractsWithIssuer;

    public function __construct(protected FacturamaClient $facturama) {}

    public function __invoke(Invoice $invoice, float $amount, string $paymentDate, string $paymentForm, ?User $actor = null, ?ClientPayment $payment = null): PaymentComplement
    {
        if ($invoice->status !== 'issued' || $invoice->payment_method !== 'PPD') {
            throw new \DomainException('Solo las facturas vigentes a crédito (PPD) llevan complemento de pago.');
        }
        if (! $invoice->uuid || ! $invoice->fiscal_entity_id) {
            throw new \DomainException('La factura no se timbró con un emisor del multiemisor; no se le puede emitir complemento desde aquí.');
        }
        if (! preg_match('/^\d{2}$/', $paymentForm) || $paymentForm === '99') {
            throw new \DomainException('Escoge la forma en que se pagó (transferencia, efectivo…); «99 Por definir» no vale en un complemento.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate) || $paymentDate > now()->toDateString()) {
            throw new \DomainException('La fecha de pago no puede ser futura.');
        }

        $invoice->loadMissing('client', 'fiscalEntity');
        $issuer = $invoice->fiscalEntity;
        $client = $invoice->client;
        $this->ensureIssuerReady($issuer, $client);

        $result = DB::transaction(function () use ($invoice, $issuer, $client, $amount, $paymentDate, $paymentForm, $actor, $payment) {
            FiscalEntity::whereKey($issuer->id)->lockForUpdate()->first();
            Invoice::whereKey($invoice->id)->lockForUpdate()->first();

            $previous = PaymentComplement::where('invoice_id', $invoice->id)->where('status', 'issued')->get(['amount']);
            $totalCents = (int) round((float) $invoice->total * 100);
            $previousBalance = $totalCents - (int) round($previous->sum('amount') * 100);
            $paid = (int) round($amount * 100);

            if ($paid <= 0) {
                throw new \DomainException('El monto pagado debe ser mayor a cero.');
            }
            if ($paid > $previousBalance) {
                throw new \DomainException(sprintf('La factura solo debe $%s; el complemento no puede ser por más.', number_format($previousBalance / 100, 2)));
            }

            $folio = $this->nextComplementFolio($issuer);
            $series = ($issuer->invoice_series ?: '') . 'P';
            $partiality = $previous->count() + 1;
            $payload = $this->buildPayload($invoice, $issuer, $client, $series, $folio, $paymentDate, $paymentForm, $paid, $previousBalance, $partiality);

            $base = [
                'invoice_id'        => $invoice->id,
                'fiscal_entity_id'  => $issuer->id,
                'client_payment_id' => $payment?->id ?? $invoice->client_payment_id,
                'issued_by_user_id' => $actor?->id,
                'series'            => $series,
                'folio'             => (string) $folio,
                'payment_date'      => $paymentDate,
                'payment_form'      => $paymentForm,
                'amount'            => $paid / 100,
                'partiality'        => $partiality,
                'previous_balance'  => $previousBalance / 100,
                'remaining_balance' => ($previousBalance - $paid) / 100,
                'request_snapshot'  => $payload,
            ];

            try {
                $response = $this->facturama->issueCfdiLite($payload);
            } catch (\Throwable $e) {
                PaymentComplement::create($base + ['status' => 'error', 'error_message' => mb_substr($e->getMessage(), 0, 1000)]);

                return $e;
            }

            $facturamaId = $response['Id'] ?? null;
            $uuid = $response['Complement']['TaxStamp']['Uuid'] ?? null;
            [$xml, $pdf] = $facturamaId ? $this->storeFiles($facturamaId, $client) : [null, null];

            return PaymentComplement::create($base + [
                'facturama_id'      => $facturamaId,
                'uuid'              => $uuid ? strtoupper($uuid) : null,
                'status'            => 'issued',
                'xml_path'          => $xml,
                'pdf_path'          => $pdf,
                'response_snapshot' => $response,
            ]);
        });

        if ($result instanceof \Throwable) {
            throw new \DomainException($result->getMessage(), 0, $result);
        }

        return $result;
    }

    protected function nextComplementFolio(FiscalEntity $issuer): int
    {
        return ((int) PaymentComplement::where('fiscal_entity_id', $issuer->id)->where('status', '!=', 'error')
            ->pluck('folio')->map(fn ($f) => (int) preg_replace('/\D/', '', (string) $f))->max()) + 1;
    }

    protected function buildPayload(Invoice $invoice, FiscalEntity $issuer, $client, string $series, int $folio, string $date, string $form, int $paid, int $previousBalance, int $partiality): array
    {
        $pesos = fn (int $cents) => round($cents / 100, 2);
        $totalCents = (int) round((float) $invoice->total * 100);
        $proportion = $totalCents > 0 ? $paid / $totalCents : 0;

        // Los impuestos de la factura, en proporción a lo pagado.
        $taxes = collect($invoice->request_snapshot['Items'][0]['Taxes'] ?? [])->map(fn (array $t) => [
            'Name'        => $t['Name'],
            'Base'        => $pesos((int) round($t['Base'] * 100 * $proportion)),
            'Rate'        => $t['Rate'],
            'Total'       => $pesos((int) round($t['Total'] * 100 * $proportion)),
            'IsRetention' => (bool) $t['IsRetention'],
        ])->values()->all();

        $related = array_filter([
            'TaxObject'             => $taxes ? '02' : '01',
            'Uuid'                  => $invoice->uuid,
            'Serie'                 => $invoice->series ?: null,
            'Folio'                 => $invoice->folio ?: null,
            'Currency'              => $invoice->currency ?: 'MXN',
            'ExchangeRate'          => 1,
            'PaymentMethod'         => 'PPD',
            'PartialityNumber'      => $partiality,
            'PreviousBalanceAmount' => $pesos($previousBalance),
            'AmountPaid'            => $pesos($paid),
            'ImpSaldoInsoluto'      => $pesos($previousBalance - $paid),
            'Taxes'                 => $taxes ?: null,
        ], fn ($v) => $v !== null);

        return [
            'NameId'          => '14',      // Complemento de pago
            'CfdiType'        => 'P',
            'Serie'           => $series,
            'Folio'           => (string) $folio,
            'ExpeditionPlace' => $issuer->tax_zip_code,
            'Exportation'     => '01',
            'Issuer' => [
                'Rfc'          => strtoupper($issuer->rfc),
                'Name'         => CfdiTaxes::fiscalName($issuer->legal_name, $issuer->rfc),
                'FiscalRegime' => $issuer->tax_regime,
            ],
            // El mismo receptor que la factura (puede ser una de las razones
            // sociales del cliente), con el uso que exige el SAT para un pago.
            'Receiver' => array_merge($invoice->request_snapshot['Receiver'] ?? [
                'Rfc'          => strtoupper(trim($client->rfc)),
                'Name'         => CfdiTaxes::fiscalName($client->legal_name ?: $client->business_name, $client->rfc),
                'FiscalRegime' => (string) $client->tax_regime,
                'TaxZipCode'   => $client->tax_zip_code,
            ], ['CfdiUse' => 'CP01']),
            // El concepto fijo que exige el Anexo 20 para un comprobante de pago.
            'Items' => [[
                'ProductCode' => '84111506',
                'Description' => 'Pago',
                'UnitCode'    => 'ACT',
                'UnitPrice'   => 0,
                'Quantity'    => 1,
                'Subtotal'    => 0,
                'TaxObject'   => '01',
                'Total'       => 0,
            ]],
            'Complemento' => [
                'Payments' => [[
                    // Mediodía: una hora fija evita que la zona horaria lo mueva de día.
                    'Date'             => "{$date}T12:00:00",
                    'PaymentForm'      => $form,
                    'Currency'         => $invoice->currency ?: 'MXN',
                    'ExchangeRate'     => 1,
                    'Amount'           => $pesos($paid),
                    'RelatedDocuments' => [$related],
                ]],
            ],
        ];
    }

    /**
     * Lo que se propone para el complemento de un cobro: el depósito del
     * banco si está conciliado, si no, el saldo; y su fecha y forma.
     *
     * @return array{amount: float, date: string, form: string}|null
     */
    public static function proposalFor(Invoice $invoice): ?array
    {
        if ($invoice->status !== 'issued' || $invoice->payment_method !== 'PPD') {
            return null;
        }
        $payment = $invoice->payment;
        if (! $payment || ! in_array($payment->status, ['conciliado', 'registrado'], true) || ! $payment->paid_at) {
            return null; // todavía no se cobra
        }
        $balance = $invoice->outstandingBalance();
        if ($balance <= 0) {
            return null;
        }
        $deposit = $payment->bankMovements()->first();
        $amount = $deposit ? min($balance, (float) $deposit->amount) : $balance;

        return [
            'amount' => round($amount, 2),
            'date'   => min($payment->paid_at->toDateString(), now()->toDateString()),
            'form'   => match ($payment->payment_method) {
                'efectivo' => '01', 'cheque' => '02', 'tarjeta' => '04', default => '03',
            },
        ];
    }
}
