<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InsufficientCashException extends BusinessException
{
    public function __construct(string $message = 'Cash tendered is less than the total amount due.')
    {
        parent::__construct($message, 'INSUFFICIENT_CASH', 422);
    }
}
