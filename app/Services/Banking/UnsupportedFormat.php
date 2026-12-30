<?php

namespace App\Services\Banking;

/** No hay lector para ese banco o esa extensión. El mensaje dice qué falta. */
class UnsupportedFormat extends \RuntimeException
{
}
