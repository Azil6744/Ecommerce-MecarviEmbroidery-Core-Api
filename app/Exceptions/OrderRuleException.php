<?php

namespace App\Exceptions;

/** An order rule was broken (verification hold, closed order, ...). Shown to the person making the request. */
class OrderRuleException extends ReplacementException
{
}
