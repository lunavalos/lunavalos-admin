<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\BankStatementImport;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lee un estado de cuenta y, si no es vista previa, guarda sus movimientos
 * nuevos y propone la conciliación de cada depósito.
 *
 * Revisar es gratis y no escribe nada: el resumen dice qué entraría.
 */
class StatementImporter
{
    public function import(BankAccount $account, string $path, string $fileName, ?User $user, bool $dryRun): array
    {
        if (! $account->is_active) {
            throw new StatementRejected("La cuenta «{$account->alias}» está desactivada.");
        }

        $reader = ReaderRegistry::for($account->bank, $fileName);
        $result = $reader->read($path);
        $this->ensureSameAccount($account, $result->header);

        $existing = BankMovement::where('bank_account_id', $account->id)
            ->whereIn('fingerprint', array_map(fn ($r) => $r->fingerprint, $result->rows))
            ->pluck('fingerprint')
            ->flip();

        $new = array_values(array_filter($result->rows, fn (StatementRow $r) => ! isset($existing[$r->fingerprint])));

        $movements = collect($new)->map(function (StatementRow $row) use ($account) {
            $counterparty = Counterparty::extract($row->description);

            return new BankMovement([
                'bank_account_id'       => $account->id,
                'date'                  => $row->date,
                'reference'             => $row->reference ? mb_substr($row->reference, 0, 60) : null,
                'description'           => $row->description,
                'flow'                  => $row->flow,
                'amount'                => $row->amountCents / 100,
                'balance'               => $row->balanceCents !== null ? $row->balanceCents / 100 : null,
                'fingerprint'           => $row->fingerprint,
                'counterparty_name'     => $counterparty['name'],
                'counterparty_account'  => $counterparty['account'],
                'counterparty_rfc'      => $counterparty['rfc'],
                'reconciliation_status' => 'pendiente',
                'raw'                   => $row->raw + ['location' => $row->location],
            ]);
        });

        $deposits = $movements->where('flow', 'ingreso');
        (new PaymentMatcher())->suggest($deposits);

        $summary = [
            'file_name'         => $fileName,
            'format'            => $reader->id(),
            'period_start'      => $result->header['period_start'] ?? collect($result->rows)->min('date'),
            'period_end'        => $result->header['period_end'] ?? collect($result->rows)->max('date'),
            'read'              => count($result->rows),
            'imported'          => count($new),
            'duplicated'        => count($result->rows) - count($new),
            'deposits'          => $deposits->count(),
            'deposits_total'    => round((float) $deposits->sum('amount'), 2),
            'withdrawals'       => $movements->where('flow', 'egreso')->count(),
            'withdrawals_total' => round((float) $movements->where('flow', 'egreso')->sum('amount'), 2),
            'with_client'       => $deposits->whereNotNull('client_id')->count(),
            'with_payment'      => $deposits->whereNotNull('suggested_client_payment_id')->count(),
            'warnings'          => $result->warnings,
            'dry_run'           => $dryRun,
            'preview'           => $this->preview($deposits),
        ];

        if ($dryRun) {
            return $summary;
        }

        DB::transaction(function () use ($account, $user, $fileName, $reader, $result, $summary, $movements, &$importId) {
            $import = BankStatementImport::create([
                'bank_account_id' => $account->id,
                'user_id'         => $user?->id,
                'file_name'       => mb_substr($fileName, 0, 250),
                'format'          => $reader->id(),
                'period_start'    => $summary['period_start'],
                'period_end'      => $summary['period_end'],
                'opening_balance' => isset($result->header['opening_cents']) ? $result->header['opening_cents'] / 100 : null,
                'closing_balance' => isset($result->header['closing_cents']) ? $result->header['closing_cents'] / 100 : null,
                'rows_read'       => $summary['read'],
                'rows_imported'   => $summary['imported'],
                'rows_duplicated' => $summary['duplicated'],
                'warnings'        => $result->warnings,
            ]);
            foreach ($movements as $movement) {
                $movement->bank_statement_import_id = $import->id;
                $movement->save();
            }
            $importId = $import->id;
        });

        return $summary + ['import_id' => $importId];
    }

    /** Lo que el banco dice de sí mismo contra lo capturado en la cuenta. */
    private function ensureSameAccount(BankAccount $account, ?array $header): void
    {
        if (! $header) {
            return;
        }
        if ($account->clabe && $header['clabe'] && $account->clabe !== $header['clabe']) {
            throw new StatementRejected("Este estado de cuenta es de la CLABE {$header['clabe']}, y la cuenta «{$account->alias}» tiene la {$account->clabe}. No se importó nada.");
        }
        $mine = preg_replace('/\D/', '', (string) $account->account_number);
        $theirs = preg_replace('/\D/', '', (string) $header['account_number']);
        if ($mine !== '' && $theirs !== '' && ! str_ends_with($mine, $theirs) && ! str_ends_with($theirs, $mine)) {
            throw new StatementRejected("Este estado de cuenta es de la cuenta {$theirs}, y «{$account->alias}» es la {$mine}. No se importó nada.");
        }
    }

    private function preview($deposits): array
    {
        $clients = Client::whereKey($deposits->pluck('client_id')->filter()->unique())->pluck('business_name', 'id');
        $payments = ClientPayment::whereKey($deposits->pluck('suggested_client_payment_id')->filter())->get(['id', 'concept', 'due_date'])->keyBy('id');

        return $deposits->take(100)->map(fn (BankMovement $m) => [
            'date'         => $m->date?->toDateString() ?? (string) $m->date,
            'amount'       => (float) $m->amount,
            'counterparty' => $m->counterparty_name,
            'client'       => $m->client_id ? ($clients[$m->client_id] ?? null) : null,
            'payment'      => $m->suggested_client_payment_id ? ($payments[$m->suggested_client_payment_id]?->concept) : null,
            'reason'       => $m->suggestion_reason,
        ])->values()->all();
    }
}
