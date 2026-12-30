<?php

namespace App\Services\Sat;

use App\Models\BankMovement;
use App\Models\ReceivedInvoice;
use App\Services\Banking\PaymentMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Qué retiro del banco pagó una factura de proveedor. **Solo propone**: la
 * liga la confirma un administrador.
 *
 * Candidatos: retiros de las cuentas del mismo emisor, sin factura ligada,
 * por el total de la factura (±1 peso), entre 30 días antes y 60 después de
 * su fecha. Se ordenan poniendo primero los que traen el RFC o el nombre del
 * proveedor, y luego por cercanía en fechas.
 */
class ExpenseMatcher
{
    public const TOLERANCE_CENTS = 100;

    /** @return Collection<int, array{movement: BankMovement, why: string}> */
    public static function candidates(ReceivedInvoice $invoice, int $limit = 3): Collection
    {
        $total = (float) $invoice->total * (float) ($invoice->currency === 'MXN' ? 1 : ($invoice->exchange_rate ?: 1));
        $date = Carbon::parse($invoice->issued_at)->startOfDay();
        $tolerance = self::TOLERANCE_CENTS / 100;

        $movements = BankMovement::query()
            ->where('flow', 'egreso')
            ->whereHas('bankAccount', fn ($q) => $q->where('fiscal_entity_id', $invoice->fiscal_entity_id))
            ->whereDoesntHave('receivedInvoices')
            ->whereBetween('amount', [$total - $tolerance, $total + $tolerance])
            ->whereBetween('date', [$date->copy()->subDays(30)->toDateString(), $date->copy()->addDays(60)->toDateString()])
            ->with('bankAccount:id,alias')
            ->get();

        $issuerTokens = PaymentMatcher::tokens($invoice->issuer_name);

        return $movements
            ->map(function (BankMovement $m) use ($invoice, $issuerTokens, $date) {
                $byRfc = $m->counterparty_rfc && $m->counterparty_rfc === $invoice->issuer_rfc;
                $shared = array_intersect($issuerTokens, PaymentMatcher::tokens($m->counterparty_name ?: $m->description));
                $score = ($byRfc ? 100 : 0) + count($shared) * 10;

                return [
                    'movement' => $m,
                    'score'    => $score,
                    'days'     => abs($date->diffInDays(Carbon::parse($m->date), false)),
                    'why'      => $byRfc ? 'mismo RFC y monto' : ($shared ? 'nombre parecido y mismo monto' : 'solo coincide el monto'),
                ];
            })
            ->sortBy([['score', 'desc'], ['days', 'asc']])
            ->take($limit)
            ->values();
    }
}
