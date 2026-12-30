<?php

namespace App\Services\Banking\Readers;

use App\Services\Banking\StatementResult;

/**
 * Contrato común de los lectores de estado de cuenta. Agregar un banco es
 * escribir una clase que cumpla esto y registrarla en ReaderRegistry.
 */
interface StatementReader
{
    /** Se guarda en `bank_statement_imports.format`. */
    public function id(): string;

    /** El banco al que aplica, como se escribe en `bank_accounts.bank`. */
    public function bank(): string;

    /** Otras formas en que la gente escribe ese banco. @return string[] */
    public function aliases(): array;

    public function label(): string;

    /** Extensiones que acepta, con punto y en minúsculas. @return string[] */
    public function extensions(): array;

    public function read(string $path): StatementResult;
}
