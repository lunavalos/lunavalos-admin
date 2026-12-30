<?php

namespace App\Services\Banking\Readers;

use App\Services\Banking\PdfLines;
use App\Services\Banking\StatementRejected;
use App\Services\Banking\StatementResult;
use App\Services\Banking\StatementRow;
use App\Services\Banking\Text;

/**
 * Lector del estado de cuenta de Banamex en PDF, tal como lo entrega el banco.
 * Determinista, sin IA. Portado de macadam-sistema (src/lib/bancos/banamex-pdf.ts).
 *
 *   - Carátula con `Período Del 1 al 31 de agosto del 2026`, número de cuenta,
 *     CLABE y un resumen con saldo anterior, `(+) 14 Depósitos`,
 *     `(-) 20 Retiros/compras/…` y saldo al corte.
 *   - La tabla «Detalle de Operaciones» (`FECHA CONCEPTO RETIROS DEPÓSITOS
 *     SALDO`), que arranca en `SALDO ANTERIOR` y continúa de página en página.
 *   - Cada movimiento empieza con la fecha (`03 AGO`) y su concepto ocupa
 *     varios renglones; el importe y el saldo vienen al final del último.
 *
 * Si fue depósito o retiro se saca del saldo, no de la columna: si el saldo
 * anterior más el importe da el nuevo, entró; restando, salió. Un renglón cuyo
 * saldo no cambia es informativo y se omite con aviso. Lo leído se coteja
 * contra la carátula: si no cuadra, no se importa nada.
 */
class BanamexPdfReader implements StatementReader
{
    private const SHORT_MONTHS = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
    private const LONG_MONTHS = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];
    private const AMOUNT = '(-?[\d,]+\.\d{2})';

    public function id(): string { return 'banamex-pdf'; }
    public function bank(): string { return 'Banamex'; }
    public function aliases(): array { return ['Citibanamex', 'Banco Nacional de México']; }
    public function label(): string { return 'PDF del estado de cuenta, como lo da el banco'; }
    public function extensions(): array { return ['.pdf']; }

    public function read(string $path): StatementResult
    {
        return self::interpret(PdfLines::fromFile($path));
    }

    /** @param  string[][]  $rawPages */
    public static function interpret(array $rawPages): StatementResult
    {
        $pages = array_map(
            fn ($p) => array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/\s+/u', ' ', $l)), $p), fn ($l) => $l !== '')),
            $rawPages,
        );
        $all = array_merge([], ...$pages);
        $flat = array_map([Text::class, 'normalize'], $all);
        $warnings = [];

        $months = implode('|', [...self::SHORT_MONTHS, 'SET']);
        $start = "/^(\d{1,2}) ({$months}) (.*)$/i";
        $close = '/^(.*?)\s*\$? ?' . self::AMOUNT . ' ' . self::AMOUNT . '$/';
        $amount = self::AMOUNT;

        $isTableHeader = fn (string $l) => (bool) preg_match('/^FECHA CONCEPTO RETIROS DEPOSITOS SALDO/', $l);
        if (! array_filter($flat, $isTableHeader)) {
            throw new StatementRejected(count($all) === 0
                ? 'Ese PDF no trae texto: parece un escaneo o una foto. Descarga el estado de cuenta desde la banca en línea.'
                : 'No se encontró la tabla de movimientos. ¿Es un estado de cuenta de Banamex?');
        }

        // --- Carátula ---
        $period = self::readPeriod($flat);
        if (! $period) {
            throw new StatementRejected('No se encontró el periodo del estado de cuenta (la línea «Período Del … al …»).');
        }

        $first = function (string $regex, int $group = 1) use ($flat) {
            foreach ($flat as $l) {
                if (preg_match($regex, $l, $m)) {
                    return $group === 0 ? $m : $m[$group];
                }
            }
            return null;
        };
        $accountNumber = $first('/NUMERO DE CUENTA DE CHEQUES (\d{6,})/');
        $clabe = $first('/CLABE INTERBANCARIA (\d{18})/');
        $summaryDeposits = $first("/^\(\+\) (\d+) DEPOSITOS {$amount}/", 0);
        $summaryWithdrawals = $first("/^\(-\) (\d+) RETIROS.* {$amount}$/", 0);
        $summaryFinal = $first("/^SALDO AL CORTE {$amount}$/");

        // --- Tabla ---
        $drafts = [];
        $balance = null;
        $opening = null;
        $done = false;
        $open = null;

        $informative = function (array $o, string $why) use (&$warnings) {
            $warnings[] = sprintf('Renglón informativo en página %d, «%d %s %s»: %s; se omitió.',
                $o['page'], $o['day'], self::SHORT_MONTHS[$o['month']], mb_substr($o['lines'][0] ?? '', 0, 40), $why);
        };

        foreach ($pages as $p => $lines) {
            if ($done) {
                break;
            }
            $inTable = false;
            foreach ($lines as $line) {
                $plain = Text::normalize($line);

                if ($isTableHeader($plain)) {
                    $inTable = true;
                    continue;
                }
                if (! $inTable) {
                    continue;
                }

                if (str_starts_with($plain, 'SALDO ANTERIOR')) {
                    if ($opening !== null) {
                        // Otra cuenta del mismo estado (Ahorro Fácil): aquí acaba la de cheques.
                        $done = true;
                        break;
                    }
                    preg_match("/{$amount}/", $plain, $m);
                    $balance = $opening = Text::cents($m[1] ?? '') ?? 0;
                    continue;
                }

                $isStart = preg_match($start, $line, $s);
                if ($isStart) {
                    if ($open) {
                        $informative($open, 'no trae importe');
                    }
                    $open = ['page' => $p + 1, 'day' => (int) $s[1], 'month' => self::shortMonth($s[2]), 'lines' => []];
                }
                if (! $open) {
                    continue;
                }

                $text = $isStart ? $s[3] : $line;
                if (! preg_match($close, $text, $c)) {
                    $open['lines'][] = $text;
                    continue;
                }
                if ($c[1] !== '') {
                    $open['lines'][] = $c[1];
                }

                $movementAmount = Text::cents($c[2]);
                $newBalance = Text::cents($c[3]);
                $place = sprintf('página %d, «%d %s %s»', $open['page'], $open['day'], self::SHORT_MONTHS[$open['month']], mb_substr($open['lines'][0] ?? '', 0, 40));

                if ($balance === null) {
                    throw new StatementRejected('No se encontró el saldo anterior al inicio de la tabla, y sin él no se puede saber qué fue depósito y qué fue retiro.');
                }

                if ($newBalance === $balance) {
                    $informative($open, 'el saldo no cambió (dice ' . Text::pesos($movementAmount) . ')');
                    $open = null;
                    continue;
                }

                if ($balance + $movementAmount === $newBalance) {
                    $flow = 'ingreso';
                } elseif ($balance - $movementAmount === $newBalance) {
                    $flow = 'egreso';
                } else {
                    throw new StatementRejected(sprintf(
                        'El saldo no cuadra en %s: venía en %s, el movimiento es de %s y el banco dice que quedó en %s. Suele querer decir que se saltó un renglón; no se importó nada.',
                        $place, Text::pesos($balance), Text::pesos($movementAmount), Text::pesos($newBalance),
                    ));
                }

                $balance = $newBalance;
                $drafts[] = $open + ['amount' => $movementAmount, 'balance' => $newBalance, 'flow' => $flow];
                $open = null;
            }
        }
        if ($open) {
            $informative($open, 'no trae importe');
        }

        if ($opening === null) {
            throw new StatementRejected('No se encontró el renglón «SALDO ANTERIOR» de la tabla de movimientos.');
        }

        // --- Verificación contra la carátula ---
        $deposits = array_values(array_filter($drafts, fn ($d) => $d['flow'] === 'ingreso'));
        $withdrawals = array_values(array_filter($drafts, fn ($d) => $d['flow'] === 'egreso'));
        $depositsTotal = array_sum(array_column($deposits, 'amount'));
        $withdrawalsTotal = array_sum(array_column($withdrawals, 'amount'));
        $problems = [];

        $compare = function (string $what, ?array $bank, int $count, int $total) use (&$problems) {
            if (! $bank) {
                return;
            }
            if ((int) $bank[1] !== $count) {
                $problems[] = "{$what}: el banco dice {$bank[1]} movimientos y se leyeron {$count}";
            }
            $bankTotal = Text::cents($bank[2]);
            if ($bankTotal !== $total) {
                $problems[] = "{$what}: el banco dice " . Text::pesos($bankTotal) . ' y se leyeron ' . Text::pesos($total);
            }
        };
        $compare('depósitos', $summaryDeposits, count($deposits), $depositsTotal);
        $compare('retiros', $summaryWithdrawals, count($withdrawals), $withdrawalsTotal);
        if ($summaryFinal !== null && Text::cents($summaryFinal) !== $balance) {
            $problems[] = 'saldo al corte: el banco dice ' . Text::pesos(Text::cents($summaryFinal)) . ' y la tabla termina en ' . Text::pesos($balance);
        }
        if (! $summaryDeposits || ! $summaryWithdrawals || $summaryFinal === null) {
            $warnings[] = 'No se encontró completo el resumen de la carátula (depósitos, retiros, saldo al corte); lo leído solo se verificó renglón por renglón contra el saldo.';
        }
        if ($problems) {
            throw new StatementRejected('Lo leído no cuadra con la carátula del estado de cuenta (' . implode('; ', $problems) . '). No se importó nada.');
        }

        // --- Filas ---
        $rows = [];
        $seen = [];
        foreach ($drafts as $d) {
            $year = $d['month'] === $period['month_end'] ? $period['year_end'] : $period['year_start'];
            $date = sprintf('%04d-%02d-%02d', $year, $d['month'] + 1, $d['day']);
            // Banamex parte el concepto a media palabra: se junta con espacio.
            $description = implode(' ', $d['lines']);

            $tracking = preg_match('/RASTREO:? ?([A-Z0-9]{10,})/i', $description, $m) ? $m[1] : null;
            $reference = $tracking ?? (preg_match('/REF\.? ?(\d{7,})/i', $description, $m) ? $m[1] : null);
            // El saldo en que quedó la cuenta distingue a dos movimientos gemelos.
            $distinctive = $reference ?? "saldo:{$d['balance']}";
            $location = trim(sprintf('página %d, %d %s %s', $d['page'], $d['day'], self::SHORT_MONTHS[$d['month']], mb_substr($d['lines'][0] ?? '', 0, 30)));

            $fingerprint = StatementRow::fingerprint($date, $d['flow'], $d['amount'], $distinctive, $description);
            if (isset($seen[$fingerprint])) {
                throw new StatementRejected("Hay dos movimientos que no se pueden distinguir entre sí ({$location}). No se importó nada.");
            }
            $seen[$fingerprint] = true;

            $rows[] = new StatementRow(
                location: $location,
                date: $date,
                reference: $reference,
                description: $description,
                flow: $d['flow'],
                amountCents: $d['amount'],
                balanceCents: $d['balance'],
                fingerprint: $fingerprint,
                raw: ['page' => $d['page'], 'lines' => $d['lines']],
            );
        }

        return new StatementResult($rows, $warnings, [
            'account_number'    => $accountNumber,
            'clabe'             => $clabe,
            'period_start'      => sprintf('%04d-%02d-%02d', $period['year_start'], $period['month_start'] + 1, $period['day_start']),
            'period_end'        => sprintf('%04d-%02d-%02d', $period['year_end'], $period['month_end'] + 1, $period['day_end']),
            'opening_cents'     => $opening,
            'closing_cents'     => $balance,
            'deposits_cents'    => $depositsTotal,
            'withdrawals_cents' => $withdrawalsTotal,
        ]);
    }

    /** `Del 1 al 31 de agosto del 2026` y `Del 15 de julio al 14 de agosto de 2026`. */
    private static function readPeriod(array $flat): ?array
    {
        foreach ($flat as $line) {
            if (! preg_match('/(?:PERIODO|RESUMEN) DEL (\d{1,2})(?: DE ([A-Z]+)(?: DEL? (\d{4}))?)? AL (\d{1,2}) DE ([A-Z]+) DEL? (\d{4})/', $line, $m)) {
                continue;
            }
            $monthEnd = array_search($m[5], self::LONG_MONTHS, true);
            $monthStart = ($m[2] ?? '') !== '' ? array_search($m[2], self::LONG_MONTHS, true) : $monthEnd;
            if ($monthStart === false || $monthEnd === false) {
                continue;
            }
            $yearEnd = (int) $m[6];
            $yearStart = ($m[3] ?? '') !== '' ? (int) $m[3] : ($monthStart > $monthEnd ? $yearEnd - 1 : $yearEnd);

            return [
                'day_start' => (int) $m[1], 'month_start' => $monthStart, 'year_start' => $yearStart,
                'day_end' => (int) $m[4], 'month_end' => $monthEnd, 'year_end' => $yearEnd,
            ];
        }

        return null;
    }

    /** `SEP` y también `SET`, que algunos bancos usan para septiembre. */
    private static function shortMonth(string $text): int
    {
        $t = strtoupper($text);

        return $t === 'SET' ? 8 : (int) array_search($t, self::SHORT_MONTHS, true);
    }
}
