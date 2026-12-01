<?php

declare(strict_types=1);

namespace App\Enums;

enum DiscountKind: string
{
    case Discount = 'discount';
    case Promo = 'promo';
}
