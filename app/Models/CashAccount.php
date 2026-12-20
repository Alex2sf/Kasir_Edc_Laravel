<?php

namespace App\Models;

class CashAccount extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
