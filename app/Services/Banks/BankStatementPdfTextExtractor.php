<?php

namespace App\Services\Banks;

use RuntimeException;
use Smalot\PdfParser\Parser;

class BankStatementPdfTextExtractor
{
    public function extract(string $path): string
    {
        try {
            $text = trim((new Parser)->parseFile($path)->getText());
        } catch (\Exception $e) {
            throw new RuntimeException('No fue posible leer el PDF. Verifica que no esté dañado o protegido.', previous: $e);
        }

        if ($text === '') {
            throw new RuntimeException('El PDF no contiene texto seleccionable. Los PDF escaneados requieren OCR y no se pueden importar.');
        }
        if (mb_strlen($text) > 120_000) {
            throw new RuntimeException('El PDF contiene demasiado texto para procesarlo de una vez. Divide el extracto en archivos más pequeños.');
        }

        return $text;
    }
}
