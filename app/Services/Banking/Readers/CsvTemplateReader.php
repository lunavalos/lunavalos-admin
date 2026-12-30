<?php

namespace App\Services\Banking\Readers;

use App\Services\Banking\StatementRejected;
use App\Services\Banking\StatementResult;
use App\Services\Banking\StatementRow;
use App\Services\Banking\Text;

/**
 * La plantilla del sistema: un CSV con una fila por movimiento, para cualquier
 * banco que todavía no tenga lector propio. Columnas en cualquier orden:
 *
 *   FECHA ............. obligatoria. 15/11/2026 o 2026-11-15.
 *   CONCEPTO .......... obligatoria (también DESCRIPCIÓN, DETALLE).
 *   CARGO / ABONO ..... lo que salió y lo que entró, en columnas separadas
 *                       (también RETIRO/DEPÓSITO).
 *   IMPORTE ........... en lugar de las dos anteriores: negativo es cargo.
 *   SALDO, REFERENCIA . opcionales.
 */
class CsvTemplateReader implements StatementReader
{
    public const COLUMNS = ['FECHA', 'CONCEPTO', 'CARGO', 'ABONO', 'SALDO', 'REFERENCIA'];

    private const ALIASES = [
        'date'      => ['FECHA', 'FECHA OPERACION', 'FECHA DE OPERACION', 'FECHA MOVIMIENTO'],
        'concept'   => ['CONCEPTO', 'DESCRIPCION', 'DETALLE', 'MOVIMIENTO'],
        'charge'    => ['CARGO', 'CARGOS', 'RETIRO', 'RETIROS', 'EGRESO', 'EGRESOS'],
        'credit'    => ['ABONO', 'ABONOS', 'DEPOSITO', 'DEPOSITOS', 'INGRESO', 'INGRESOS'],
        'amount'    => ['IMPORTE', 'MONTO'],
        'balance'   => ['SALDO', 'SALDO FINAL'],
        'reference' => ['REFERENCIA', 'FOLIO', 'REF'],
    ];

    public function id(): string { return 'plantilla-csv'; }
    public function bank(): string { return '*'; }
    public function aliases(): array { return []; }
    public function label(): string { return 'Plantilla CSV del sistema (cualquier banco)'; }
    public function extensions(): array { return ['.csv']; }

    public function read(string $path): StatementResult
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            throw new StatementRejected('No se pudo abrir el archivo.');
        }

        $first = fgets($handle);
        $delimiter = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : ',';
        rewind($handle);

        $rows = [];
        $warnings = [];
        $map = null;
        $line = 0;
        $seen = [];

        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;
            if ($map === null) {
                $map = $this->headerMap($cells);
                if ($map === null) {
                    continue; // renglones de título antes del encabezado
                }
                continue;
            }
            $get = fn (string $k) => isset($map[$k]) ? trim((string) ($cells[$map[$k]] ?? '')) : '';

            $date = $this->date($get('date'));
            $concept = $get('concept');
            if ($date === null && $concept === '') {
                continue;
            }
            if ($date === null) {
                $warnings[] = "Fila {$line}: la fecha «{$get('date')}» no se entiende; se omitió.";
                continue;
            }

            $charge = Text::cents($get('charge'));
            $credit = Text::cents($get('credit'));
            $amount = Text::cents($get('amount'));
            if ($credit) {
                [$flow, $cents] = ['ingreso', abs($credit)];
            } elseif ($charge) {
                [$flow, $cents] = ['egreso', abs($charge)];
            } elseif ($amount) {
                [$flow, $cents] = [$amount < 0 ? 'egreso' : 'ingreso', abs($amount)];
            } else {
                $warnings[] = "Fila {$line}: no trae importe; se omitió.";
                continue;
            }

            $reference = $get('reference') ?: null;
            $balance = Text::cents($get('balance'));
            $fingerprint = StatementRow::fingerprint($date, $flow, $cents, $reference ?? ($balance !== null ? "saldo:{$balance}" : "fila:{$line}"), $concept);
            if (isset($seen[$fingerprint])) {
                $warnings[] = "Fila {$line}: es idéntica a otra del mismo archivo; se omitió.";
                continue;
            }
            $seen[$fingerprint] = true;

            $rows[] = new StatementRow(
                location: "fila {$line}",
                date: $date,
                reference: $reference,
                description: $concept,
                flow: $flow,
                amountCents: $cents,
                balanceCents: $balance,
                fingerprint: $fingerprint,
                raw: ['line' => $line, 'cells' => $cells],
            );
        }
        fclose($handle);

        if ($map === null) {
            throw new StatementRejected('No se encontró el encabezado de la plantilla. Debe tener al menos FECHA, CONCEPTO y CARGO/ABONO o IMPORTE.');
        }

        return new StatementResult($rows, $warnings);
    }

    private function headerMap(array $cells): ?array
    {
        $map = [];
        foreach ($cells as $i => $cell) {
            $name = Text::normalize(preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell));
            foreach (self::ALIASES as $key => $names) {
                if (! isset($map[$key]) && in_array($name, $names, true)) {
                    $map[$key] = $i;
                }
            }
        }
        $hasAmount = isset($map['amount']) || isset($map['charge']) || isset($map['credit']);

        return isset($map['date'], $map['concept']) && $hasAmount ? $map : null;
    }

    private function date(string $text): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{2,4})$#', $text, $m)) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
            return checkdate((int) $m[2], (int) $m[1], $year) ? sprintf('%04d-%02d-%02d', $year, $m[2], $m[1]) : null;
        }

        return null;
    }
}
