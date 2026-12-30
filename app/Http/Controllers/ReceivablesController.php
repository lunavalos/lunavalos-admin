<?php

namespace App\Http\Controllers;

use App\Actions\Invoices\IssuePaymentComplement;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Services\Facturama\CfdiTaxes;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/**
 * Cuentas por cobrar: quién nos debe, cuánto y desde cuándo. Solo administradores.
 *
 *  - Facturas timbradas cuyo cobro no ha llegado (el pago sigue en
 *    `facturado`): lo que se debe es el total del CFDI, o su saldo si es PPD.
 *  - Pagos programados sin factura: lo que se espera que llegue al banco,
 *    ya con IVA y retenciones según el emisor del cliente (CfdiTaxes). Sin
 *    emisor asignado se muestra el monto antes de IVA y se avisa.
 *  - Aparte: complementos de pago por emitir (PPD ya cobradas).
 *
 * Antigüedad por fecha de vencimiento del pago. Lo que vence en más de 30
 * días no entra a la lista; solo se suma como "programado a futuro".
 */
class ReceivablesController extends Controller implements HasMiddleware
{
    public const BUCKETS = ['por_vencer', 'd1_30', 'd31_60', 'd61_90', 'd90'];
    private const WINDOW_DAYS = 30;

    public static function middleware(): array
    {
        return [new Middleware('can:manage-banking')];
    }

    public function index(Request $request)
    {
        $entityId = $request->integer('fiscal_entity_id') ?: null;
        $today = Carbon::today();
        $items = collect();
        $future = 0.0;

        // 1) Facturas timbradas sin cobrar.
        $invoices = Invoice::query()
            ->where('status', 'issued')
            ->whereHas('payment', fn ($q) => $q->where('status', 'facturado'))
            ->with(['payment:id,client_id,billing_profile_id,concept,due_date,status,contract_id', 'payment.billingProfile:id,name', 'client:id,business_name', 'fiscalEntity:id,name', 'contract:id,contract_number'])
            ->when($entityId, fn ($q) => $q->where('fiscal_entity_id', $entityId))
            ->get();
        $invoicedPaymentIds = Invoice::where('status', 'issued')->pluck('client_payment_id')->filter()->all();

        foreach ($invoices as $inv) {
            $amount = $inv->payment_method === 'PPD' ? $inv->outstandingBalance() : (float) $inv->total;
            if ($amount <= 0) {
                continue;
            }
            $due = $inv->payment?->due_date ?? $inv->issued_at;
            $items->push([
                'kind'        => 'factura',
                'client_id'   => $inv->client_id,
                'client'      => $inv->client?->business_name,
                'entity'      => $inv->fiscalEntity?->name,
                'billing'     => $inv->payment?->billingProfile?->name,
                'concept'     => $inv->payment?->concept,
                'reference'   => trim(($inv->series ?? '') . ($inv->folio ?? '')) . ' · ' . $inv->payment_method,
                'contract_id' => $inv->contract_id,
                'contract'    => $inv->contract?->contract_number,
                'due_date'    => $due ? Carbon::parse($due)->toDateString() : null,
                'amount'      => round($amount, 2),
                'note'        => null,
            ]);
        }

        // 2) Pagos programados sin factura.
        $payments = ClientPayment::query()
            ->where('status', 'programado')
            ->whereNotIn('id', $invoicedPaymentIds)
            ->with(['client:id,business_name,rfc,fiscal_entity_id', 'client.fiscalEntity:id,name,tax_regime', 'contract:id,contract_number', 'billingProfile:id,name,rfc'])
            ->when($entityId, fn ($q) => $q->whereHas('client', fn ($c) => $c->where('fiscal_entity_id', $entityId)))
            ->get();

        foreach ($payments as $p) {
            $entity = $p->client?->fiscalEntity;
            $sub = (int) round($p->amount_in_base * 100);
            $expected = $entity
                // Retiene según quién paga: la razón social del pago o el cliente.
                ? CfdiTaxes::compute($sub, $entity->tax_regime, CfdiTaxes::isMoralRfc($p->billingProfile?->rfc ?? $p->client->rfc))['total'] / 100
                : $sub / 100;

            if ($p->due_date && $p->due_date->gt($today->copy()->addDays(self::WINDOW_DAYS))) {
                $future += $expected;
                continue;
            }
            $items->push([
                'kind'        => 'programado',
                'client_id'   => $p->client_id,
                'client'      => $p->client?->business_name ?? 'Sin cliente',
                'entity'      => $entity?->name,
                'billing'     => $p->billingProfile?->name,
                'concept'     => $p->concept,
                'reference'   => 'sin factura',
                'contract_id' => $p->contract_id,
                'contract'    => $p->contract?->contract_number,
                'due_date'    => $p->due_date?->toDateString(),
                'amount'      => round($expected, 2),
                'note'        => $entity ? null : 'Sin emisor asignado: monto antes de IVA',
            ]);
        }

        $items = $items->map(fn ($i) => $i + ['bucket' => self::bucket($i['due_date'], $today), 'days' => $i['due_date'] ? (int) Carbon::parse($i['due_date'])->diffInDays($today, false) : 0]);

        $clients = $items->groupBy('client_id')->map(function ($rows) {
            $buckets = array_fill_keys(self::BUCKETS, 0.0);
            foreach ($rows as $r) {
                $buckets[$r['bucket']] += $r['amount'];
            }

            return [
                'client_id' => $rows->first()['client_id'],
                'client'    => $rows->first()['client'],
                'total'     => round($rows->sum('amount'), 2),
                'overdue'   => round($rows->where('days', '>', 0)->sum('amount'), 2),
                'max_days'  => max(0, (int) $rows->max('days')),
                'buckets'   => array_map(fn ($v) => round($v, 2), $buckets),
                'items'     => $rows->sortBy('due_date')->values(),
                // Cuánto debe cada una de sus razones sociales, cuando tiene varias.
                'by_billing' => $rows->whereNotNull('billing')->groupBy('billing')
                    ->map(fn ($r, $name) => ['name' => $name, 'total' => round($r->sum('amount'), 2), 'overdue' => round($r->where('days', '>', 0)->sum('amount'), 2)])
                    ->values(),
            ];
        })->sortByDesc('overdue')->values();

        $totals = array_fill_keys(self::BUCKETS, 0.0);
        foreach ($items as $i) {
            $totals[$i['bucket']] += $i['amount'];
        }

        // 3) Complementos de pago por emitir: PPD ya cobradas con saldo.
        $complements = Invoice::query()
            ->where('status', 'issued')->where('payment_method', 'PPD')
            ->when($entityId, fn ($q) => $q->where('fiscal_entity_id', $entityId))
            ->with(['client:id,business_name', 'payment'])
            ->get()
            ->map(fn (Invoice $i) => ($p = IssuePaymentComplement::proposalFor($i)) ? [
                'invoice_id'  => $i->id,
                'contract_id' => $i->contract_id,
                'client'      => $i->client?->business_name,
                'folio'       => trim(($i->series ?? '') . $i->folio),
                'paid_at'     => $p['date'],
                'amount'      => $p['amount'],
            ] : null)
            ->filter()
            ->values();

        return Inertia::render('Banking/Receivables', [
            'clients'     => $clients,
            'totals'      => array_map(fn ($v) => round($v, 2), $totals) + [
                'all'     => round($items->sum('amount'), 2),
                'overdue' => round($items->where('days', '>', 0)->sum('amount'), 2),
                'future'  => round($future, 2),
            ],
            'complements' => $complements,
            'entities'    => FiscalEntity::orderBy('name')->get(['id', 'name']),
            'filters'     => ['fiscal_entity_id' => $entityId],
            'today'       => $today->toDateString(),
        ]);
    }

    public static function bucket(?string $due, Carbon $today): string
    {
        if (! $due) {
            return 'd1_30';
        }
        $days = (int) Carbon::parse($due)->diffInDays($today, false);

        return match (true) {
            $days <= 0  => 'por_vencer',
            $days <= 30 => 'd1_30',
            $days <= 60 => 'd31_60',
            $days <= 90 => 'd61_90',
            default     => 'd90',
        };
    }
}
