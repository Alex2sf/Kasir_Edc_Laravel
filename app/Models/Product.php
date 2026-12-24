<?php

namespace App\Models;

class Product extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'hpp' => 'integer',
            'sell_price' => 'integer',
            'wholesale_price' => 'integer',
            'wholesale_min_qty' => 'integer',
            'stock' => 'integer',
            'min_stock' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Harga grosir hanya berlaku jika terisi lengkap dan memang lebih murah dari harga eceran. */
    public function hasWholesale(): bool
    {
        return $this->wholesale_price > 0
            && $this->wholesale_min_qty > 0
            && $this->wholesale_price < $this->sell_price;
    }
}
