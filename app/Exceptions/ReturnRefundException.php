<?php

namespace App\Exceptions;

use RuntimeException;

/** A refund / return step that is not allowed or could not be paid out. Shown to the admin as-is. */
class ReturnRefundException extends RuntimeException
{
    /** @param bool $declined the payment processor answered "no": the money certainly did not go out */
    public function __construct(string $message, public readonly string $errorCode = 'refund_not_allowed', public readonly int $status = 422, public readonly bool $declined = false)
    {
        parent::__construct($message);
    }
}
