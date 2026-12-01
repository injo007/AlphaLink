<?php

namespace App\Services\CloudShell;

use RuntimeException;

class CloudShellProviderException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct('Cloud Shell authorization or environment inspection failed.');
    }
}
