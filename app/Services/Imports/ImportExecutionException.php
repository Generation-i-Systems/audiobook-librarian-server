<?php

declare(strict_types=1);

namespace App\Services\Imports;

use RuntimeException;

/**
 * Why an approved, uploaded draft could not be added to the library. The code and
 * message are shown to the importer, so neither may contain a server path.
 */
class ImportExecutionException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
