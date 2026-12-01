<?php

namespace App\Exceptions;

use RuntimeException;

/** A refund / return step that is not allowed or could not be paid out. Shown to the admin as-is. */
class ReturnRefundException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'refund_not_allowed', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
