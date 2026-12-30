<?php

namespace App\Services\Banking;

final class StatementResult
{
    /**
     * @param  StatementRow[]  $rows
     * @param  string[]  $warnings
     * @param  array{account_number:?string,clabe:?string,period_start:?string,period_end:?string,opening_cents:?int,closing_cents:?int,deposits_cents:?int,withdrawals_cents:?int}|null  $header
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $warnings = [],
        public readonly ?array $header = null,
    ) {}
}
