<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\BankStatementImport;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Services\Banking\PaymentMatcher;
use App\Services\Banking\Reconciler;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/**
 * Depósitos del estado de cuenta contra la cobranza: qué ya pagó, qué se
 * propone y quién falta de pagar. Solo administradores.
 */
class BankReconciliationController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:manage-banking')];
    }

    public function index(Request $request)
    {
        $filters = $request->only(['bank_account_id', 'import', 'status', 'q']);
        $status = in_array($filters['status'] ?? null, ['pendiente', 'conciliado', 'ignorado', 'todos'], true)
            ? $filters['status'] : 'pendiente';

        $import = ! empty($filters['import']) ? BankStatementImport::find($filters['import']) : null;
        $cutoff = $import?->period_end ? Carbon::parse($import->period_end) : now();

        $movements = BankMovement::query()
            ->with([
                'bankAccount:id,alias,bank,fiscal_entity_id',
                'bankAccount.fiscalEntity:id,name',
                'client:id,business_name',
                'suggestedPayment:id,client_id,concept,amount,currency,due_date,status',
                'payments:id,client_id,concept,amount,currency,due_date,status',
                'reconciledBy:id,name',
            ])
            ->where('flow', 'ingreso')
            ->when($status !== 'todos', fn ($q) => $q->where('reconciliation_status', $status))
            ->when($filters['bank_account_id'] ?? null, fn ($q, $v) => $q->where('bank_account_id', $v))
            ->when($import, fn ($q) => $q->where('bank_statement_import_id', $import->id))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('description', 'like', "%{$v}%")
                ->orWhere('counterparty_name', 'like', "%{$v}%")
                ->orWhereHas('client', fn ($c) => $c->where('business_name', 'like', "%{$v}%"))))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(fn (BankMovement $m) => [
                'id'                   => $m->id,
                'date'                 => $m->date->toDateString(),
                'amount'               => (float) $m->amount,
                'description'          => $m->description,
                'reference'            => $m->reference,
                'counterparty_name'    => $m->counterparty_name,
                'counterparty_account' => $m->counterparty_account,
                'account'              => $m->bankAccount ? "{$m->bankAccount->alias} · {$m->bankAccount->fiscalEntity?->name}" : null,
                'status'               => $m->reconciliation_status,
                'client'               => $m->client ? ['id' => $m->client->id, 'name' => $m->client->business_name] : null,
                'suggested_payment'    => $m->suggestedPayment ? $this->paymentRow($m->suggestedPayment) : null,
                'suggestion_reason'    => $m->suggestion_reason,
                'payments'             => $m->payments->map(fn ($p) => $this->paymentRow($p))->values(),
                'reconciled_by'        => $m->reconciledBy?->name,
                'reconciled_at'        => $m->reconciled_at?->toDateTimeString(),
            ]);

        $open = PaymentMatcher::openPaymentsQuery()
            ->with(['client:id,business_name', 'contract:id,contract_number'])
            ->orderBy('due_date')
            ->get(['id', 'client_id', 'contract_id', 'concept', 'amount', 'currency', 'exchange_rate', 'due_date', 'status']);

        $proposed = BankMovement::where('reconciliation_status', 'pendiente')
            ->whereNotNull('suggested_client_payment_id')
            ->pluck('suggested_client_payment_id')
            ->flip();

        // Quién falta de pagar: lo abierto que ya venció al corte del estado de cuenta.
        $outstanding = $open
            ->filter(fn (ClientPayment $p) => $p->due_date && $p->due_date->lte($cutoff))
            ->groupBy('client_id')
            ->map(function ($payments) use ($cutoff, $proposed) {
                $client = $payments->first()->client;
                $oldest = $payments->min('due_date');

                return [
                    'client_id'    => $client?->id,
                    'client'       => $client?->business_name ?? 'Sin cliente',
                    'count'        => $payments->count(),
                    'total'        => round((float) $payments->sum(fn ($p) => $p->amount_in_base), 2),
                    'oldest_due'   => $oldest?->toDateString(),
                    'days_overdue' => $oldest ? (int) $oldest->diffInDays($cutoff) : 0,
                    'has_proposal' => $payments->contains(fn ($p) => isset($proposed[$p->id])),
                    'payments'     => $payments->map(fn ($p) => $this->paymentRow($p))->values(),
                ];
            })
            ->sortByDesc('days_overdue')
            ->values();

        $pending = BankMovement::where('flow', 'ingreso')->where('reconciliation_status', 'pendiente')
            ->when($filters['bank_account_id'] ?? null, fn ($q, $v) => $q->where('bank_account_id', $v))
            ->when($import, fn ($q) => $q->where('bank_statement_import_id', $import->id));

        return Inertia::render('Banking/Reconcile', [
            'movements'    => $movements,
            'openPayments' => $open->map(fn ($p) => $this->paymentRow($p))->values(),
            'outstanding'  => $outstanding,
            'cutoff'       => $cutoff->toDateString(),
            'clients'      => Client::orderBy('business_name')->get(['id', 'business_name']),
            'accounts'     => BankAccount::with('fiscalEntity:id,name')->orderBy('alias')->get(['id', 'alias', 'bank', 'fiscal_entity_id']),
            'imports'      => BankStatementImport::whereNull('undone_at')->with('bankAccount:id,alias')->latest()->limit(24)->get(['id', 'bank_account_id', 'file_name', 'period_start', 'period_end']),
            'filters'      => array_merge($filters, ['status' => $status]),
            'kpis'         => [
                'pending_count'    => (clone $pending)->count(),
                'pending_total'    => round((float) (clone $pending)->sum('amount'), 2),
                'suggested_count'  => (clone $pending)->whereNotNull('suggested_client_payment_id')->count(),
                'outstanding_total' => round((float) $outstanding->sum('total'), 2),
                'outstanding_clients' => $outstanding->count(),
            ],
        ]);
    }

    public function confirm(Request $request, BankMovement $movement, Reconciler $reconciler)
    {
        $data = $request->validate([
            'payment_ids'   => ['array'],
            'payment_ids.*' => ['integer', 'exists:client_payments,id'],
            'client_id'     => ['nullable', 'integer', 'exists:clients,id'],
            'concept'       => ['nullable', 'string', 'max:255'],
        ]);

        $response = $this->attempt(fn () => $reconciler->confirm(
            $movement, $data['payment_ids'] ?? [], $data['client_id'] ?? null, $request->user(), $data['concept'] ?? null,
        ), 'Depósito conciliado: la cobranza quedó actualizada.');

        return $this->remindComplements($response, $movement);
    }

    /** Si el cobro fue de una factura a crédito (PPD), falta su complemento de pago. */
    private function remindComplements($response, BankMovement $movement)
    {
        $pending = \App\Models\Invoice::query()
            ->whereIn('client_payment_id', $movement->payments()->pluck('client_payments.id'))
            ->where('status', 'issued')->where('payment_method', 'PPD')
            ->get()
            ->filter(fn ($i) => $i->outstandingBalance() > 0);

        if ($pending->isEmpty()) {
            return $response;
        }

        return $response->with('warning', 'Este cobro es de una factura a crédito (PPD): emite su complemento de pago desde los pagos del contrato ('
            . $pending->map(fn ($i) => trim(($i->series ?? '') . $i->folio))->implode(', ') . ').');
    }

    /** Confirma de un jalón los depósitos que traen pago propuesto. */
    public function confirmSuggested(Request $request, Reconciler $reconciler)
    {
        $data = $request->validate([
            'movement_ids'   => ['required', 'array', 'min:1'],
            'movement_ids.*' => ['integer', 'exists:bank_movements,id'],
        ]);

        $done = 0;
        $errors = [];
        foreach (BankMovement::whereKey($data['movement_ids'])->whereNotNull('suggested_client_payment_id')->get() as $movement) {
            try {
                $reconciler->confirm($movement, [$movement->suggested_client_payment_id], null, $request->user());
                $done++;
            } catch (\DomainException $e) {
                $errors[] = $movement->date->format('d/m') . ': ' . $e->getMessage();
            }
        }

        $response = back()->with('success', "Se conciliaron {$done} depósitos.");

        return $errors ? $response->with('warning', implode(' ', $errors)) : $response;
    }

    public function undo(BankMovement $movement, Reconciler $reconciler)
    {
        return $this->attempt(fn () => $reconciler->undo($movement), 'Conciliación deshecha: los pagos volvieron a como estaban.');
    }

    public function ignore(Request $request, BankMovement $movement, Reconciler $reconciler)
    {
        return $this->attempt(fn () => $reconciler->ignore($movement, $request->user()), 'Depósito apartado: no es pago de cliente.');
    }

    public function restore(BankMovement $movement, Reconciler $reconciler)
    {
        return $this->attempt(fn () => $reconciler->restore($movement), 'Depósito de vuelta en pendientes.');
    }

    private function attempt(callable $action, string $success)
    {
        try {
            $action();
        } catch (\DomainException $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('success', $success);
    }

    private function paymentRow(ClientPayment $p): array
    {
        return [
            'id'        => $p->id,
            'client_id' => $p->client_id,
            'client'    => $p->relationLoaded('client') ? $p->client?->business_name : null,
            'contract'  => $p->relationLoaded('contract') ? $p->contract?->contract_number : null,
            'concept'   => $p->concept,
            'amount'    => (float) $p->amount,
            'currency'  => $p->currency ?: 'MXN',
            'due_date'  => $p->due_date?->toDateString(),
            'status'    => $p->status,
        ];
    }
}
