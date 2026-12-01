<?php

namespace App\Exceptions;

use Exception;

/** A replacement rule was broken. The message is safe to show to the person making the request. */
class ReplacementException extends Exception
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render()
    {
        return response()->json(['success' => false, 'message' => $this->getMessage()], $this->status);
    }
}
