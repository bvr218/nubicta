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
            throw new RuntimeException('No fue posible extraer texto del PDF con Smalot. Verifica que el archivo no esté dañado o protegido.', previous: $e);
        }

        if (mb_strlen($text) > 120_000) {
            throw new RuntimeException('El PDF contiene demasiado texto para procesarlo de una vez. Divide el extracto en archivos más pequeños.');
        }

        return $text;
    }
}
