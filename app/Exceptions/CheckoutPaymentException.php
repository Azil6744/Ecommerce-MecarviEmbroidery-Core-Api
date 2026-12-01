<?php

namespace App\Exceptions;

use RuntimeException;

/** The payment did not go through. `extra` is added to the JSON answer (e.g. the bank's confirmation step). */
class CheckoutPaymentException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 402, public array $extra = [])
    {
        parent::__construct($message);
    }
}
