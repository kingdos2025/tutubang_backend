<?php

namespace App\Exceptions;

use RuntimeException;

class BillingException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 402)
    {
        parent::__construct($message);
    }
}
