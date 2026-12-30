<?php

namespace App\Services\Banking;

use Smalot\PdfParser\Parser;

/**
 * Saca de un PDF sus renglones de texto, página por página y de arriba abajo.
 *
 * Un PDF no guarda renglones: guarda pedazos de texto con su posición. Aquí se
 * juntan los que comparten altura y se ordenan de izquierda a derecha. Los
 * lectores de cada banco trabajan sobre ese resultado y no saben nada de PDF.
 * Es el único archivo que toca la librería.
 */
final class PdfLines
{
    /** Qué tan lejos pueden estar dos pedazos en vertical y seguir siendo el mismo renglón. */
    private const TOLERANCE = 2.5;

    /** @return string[][] */
    public static function fromFile(string $path): array
    {
        try {
            $document = (new Parser())->parseFile($path);
        } catch (\Throwable $e) {
            throw new StatementRejected('No se pudo abrir ese PDF. Si tiene contraseña, quítasela; si no, vuelve a descargarlo del banco.');
        }

        $pages = [];
        foreach ($document->getPages() as $page) {
            $pieces = [];
            foreach ($page->getDataTm() as $item) {
                $text = (string) ($item[1] ?? '');
                if ($text === '') {
                    continue;
                }
                $pieces[] = ['t' => $text, 'x' => (float) ($item[0][4] ?? 0), 'y' => (float) ($item[0][5] ?? 0)];
            }

            // De arriba abajo: en un PDF la `y` crece hacia arriba.
            usort($pieces, fn ($a, $b) => ($b['y'] <=> $a['y']) ?: ($a['x'] <=> $b['x']));

            $rows = [];
            foreach ($pieces as $piece) {
                $last = count($rows) - 1;
                if ($last >= 0 && abs($rows[$last][0]['y'] - $piece['y']) <= self::TOLERANCE) {
                    $rows[$last][] = $piece;
                } else {
                    $rows[] = [$piece];
                }
            }

            $lines = [];
            foreach ($rows as $row) {
                usort($row, fn ($a, $b) => $a['x'] <=> $b['x']);
                $line = trim(preg_replace('/\s+/u', ' ', implode(' ', array_column($row, 't'))));
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
            $pages[] = $lines;
        }

        if (self::isIllegible($pages)) {
            throw new StatementRejected('El texto de este PDF no se puede leer: parece que se volvió a imprimir o guardar como PDF. Descarga el estado de cuenta original desde la banca en línea y súbelo tal cual. No se importó nada.');
        }

        return $pages;
    }

    /** ¿El PDF trae texto, pero basura? Pasa cuando alguien lo «imprime» a PDF otra vez. */
    private static function isIllegible(array $pages): bool
    {
        $words = preg_split('/\s+/', implode(' ', array_merge(...array_values($pages ?: [[]]))), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 50) {
            return false;
        }
        $real = count(array_filter($words, fn ($w) => preg_match('/^[A-Za-zÁÉÍÓÚÑÜáéíóúñü]{3,}[.,:;)]?$/u', $w)));

        return $real / count($words) < 0.1;
    }
}
