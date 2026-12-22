<?php

namespace App\Services\Banks;

use RuntimeException;
use Throwable;

class BankPdfAiDiagnosticException extends RuntimeException
{
    public function __construct(string $message, public readonly string $diagnosticId, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
