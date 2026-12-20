<?php

namespace App\Models;

class Product extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'hpp' => 'integer',
            'sell_price' => 'integer',
            'stock' => 'integer',
            'min_stock' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
