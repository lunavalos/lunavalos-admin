<?php

namespace App\Services\Banking;

/**
 * Un movimiento tal como lo dice el banco. El importe va en centavos y
 * siempre positivo; el signo lo lleva `flow`.
 */
final class StatementRow
{
    public function __construct(
        public readonly string $location,
        public readonly string $date,          // Y-m-d
        public readonly ?string $reference,
        public readonly string $description,
        public readonly string $flow,          // ingreso | egreso
        public readonly int $amountCents,
        public readonly ?int $balanceCents,
        public readonly string $fingerprint,
        public readonly array $raw = [],
    ) {}

    /**
     * Huella anti-duplicado. Se calcula solo con lo que dice el banco, así el
     * mismo movimiento produce la misma huella venga del PDF o de la plantilla.
     */
    public static function fingerprint(string $date, string $flow, int $amountCents, ?string $distinctive, string $description): string
    {
        $base = implode('|', [
            $date,
            $flow,
            (string) $amountCents,
            $distinctive ?? '',
            mb_substr(Text::normalize($description), 0, 60),
        ]);

        return substr(hash('sha256', $base), 0, 32);
    }
}
