<?php

namespace App\Exceptions;

use RuntimeException;

class BusinessRuleException extends RuntimeException
{
    public function __construct(string $message, public int $status = 422, public ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
