<?php

namespace App\Services\Banking;

/**
 * El archivo se leyó, pero no se debe importar: no cuadra con su propia
 * carátula, es de otra cuenta o no es un estado de cuenta. El mensaje va tal
 * cual a quien lo subió.
 */
class StatementRejected extends \RuntimeException
{
}
