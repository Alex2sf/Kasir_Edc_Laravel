<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhysicalSaleItem extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'hpp' => 'integer',
            'sell_price' => 'integer',
            'subtotal' => 'integer',
            'profit' => 'integer',
        ];
    }

    public function physicalSale(): BelongsTo
    {
        return $this->belongsTo(PhysicalSale::class, 'physical_sale_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
