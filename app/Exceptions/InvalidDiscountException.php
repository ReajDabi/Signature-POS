<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InvalidDiscountException extends BusinessException
{
    public function __construct(string $message = 'Selected discount or promo is inactive, expired, or unavailable for this branch.')
    {
        parent::__construct($message, 'INVALID_DISCOUNT', 422);
    }
}
