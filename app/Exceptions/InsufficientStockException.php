<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InsufficientStockException extends BusinessException
{
    public function __construct(string $message = 'Insufficient product stock to complete this service.')
    {
        parent::__construct($message, 'INSUFFICIENT_STOCK', 422);
    }
}
