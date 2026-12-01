<?php

declare(strict_types=1);

namespace App\Enums;

enum ImportType: string
{
    case Restock = 'restock';
    case InitialStock = 'initial_stock';

    public function label(): string
    {
        return match ($this) {
            self::Restock => 'Restock Delivery',
            self::InitialStock => 'Opening / Count Reset',
        };
    }
}
