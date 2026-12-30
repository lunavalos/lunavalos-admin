<?php

namespace Tests\Unit\Banking;

use App\Services\Banking\Counterparty;
use App\Services\Banking\Readers\BanamexPdfReader;
use App\Services\Banking\StatementRejected;
use PHPUnit\Framework\TestCase;

/**
 * Un estado de cuenta con la forma del PDF de Banamex —carátula, resumen,
 * conceptos de varios renglones con el importe al final del último, un
 * movimiento partido entre páginas, la cuenta de ahorro al final— y datos
 * inventados. Mismo caso que macadam-sistema/src/lib/bancos/banamex-pdf.test.ts.
 */
class BanamexPdfReaderTest extends TestCase
{
    private function statement(string $deposits = '(+) 2 Depósitos 3,500.00'): array
    {
        return [
            [
                'Página 1 de 3',
                'Período Del 1 al 31 de agosto del 2026 Comisiones efectivamente cobradas $0.00',
                'Número de cuenta de cheques 7012345678',
                'CLABE Interbancaria 002078701234567891',
            ],
            [
                'Página 2 de 3',
                'Saldo anteriorEn Pesos Moneda Nacional 1,000.00',
                $deposits,
                '(-) 2 Retiros/compras/comis./otros cargos 700.00',
                'Saldo al corte 3,800.00',
                'FECHA CONCEPTO RETIROS DEPÓSITOS SALDO',
                'SALDO ANTERIOR 1,000.00',
                '03 AGO EXENCION COBRO COMISION',
                'ENTAR $ 500.00 1,000.00',
                '03 AGO PAGO RECIBIDO DE BBVA MEXICO',
                'POR ORDEN DE CLIENTE EJEMPLAR SA DE CV',
                'CTA.ORDENANTE',
                '012078012345678901 REF.3107260',
                'renta junio RASTREO:',
                'MBAN01002608030091375278',
            ],
            [
                'Página 3 de 3',
                'FECHA CONCEPTO RETIROS DEPÓSITOS SALDO',
                '3,000.00 4,000.00',
                '05 AGO DIS.S.T.BANAMEX SAB OBELISCO',
                'EAS TRAN 200.00 3,800.00',
                '07 AGO PAGO INTERBANCARIO A BANORTE',
                'AL BENEF. TALLER DEL NORTE CLAVE',
                'MISMO DIA 500.00 3,300.00',
                '31 AGO PAGO RECIBIDO DE BAJIO POR',
                'ORDEN DE OTRO CLIENTE',
                'RASTREO: BB4319910020443 500.00 3,800.00',
                'AHORRO FACIL',
                'FECHA CONCEPTO RETIROS DEPÓSITOS SALDO',
                'SALDO ANTERIOR 0.00',
            ],
        ];
    }

    public function test_reads_movements_and_flow_from_balance(): void
    {
        $result = BanamexPdfReader::interpret($this->statement());

        $this->assertCount(4, $result->rows);
        [$first, $atm, $transfer, $last] = $result->rows;

        $this->assertSame('2026-08-03', $first->date);
        $this->assertSame('ingreso', $first->flow);
        $this->assertSame(300000, $first->amountCents);
        $this->assertSame('MBAN01002608030091375278', $first->reference);
        $this->assertSame('egreso', $atm->flow);
        $this->assertSame('egreso', $transfer->flow);
        $this->assertSame('ingreso', $last->flow);

        $this->assertSame('002078701234567891', $result->header['clabe']);
        $this->assertSame('2026-08-01', $result->header['period_start']);
        $this->assertSame(380000, $result->header['closing_cents']);
        // La exención de comisión no movió el saldo: se avisa y se omite.
        $this->assertStringContainsString('el saldo no cambió', $result->warnings[0]);
    }

    public function test_rejects_when_summary_does_not_match(): void
    {
        $this->expectException(StatementRejected::class);
        $this->expectExceptionMessage('no cuadra con la carátula');

        BanamexPdfReader::interpret($this->statement('(+) 3 Depósitos 3,500.00'));
    }

    public function test_rejects_something_that_is_not_a_banamex_statement(): void
    {
        $this->expectException(StatementRejected::class);

        BanamexPdfReader::interpret([['Factura', 'Total 100.00']]);
    }

    public function test_extracts_counterparty_name_and_account(): void
    {
        $row = BanamexPdfReader::interpret($this->statement())->rows[0];
        $cp = Counterparty::extract($row->description);

        $this->assertSame('CLIENTE EJEMPLAR SA DE CV', $cp['name']);
        $this->assertSame('012078012345678901', $cp['account']);
    }
}
