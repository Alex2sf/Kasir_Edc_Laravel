<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PhysicalSale extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'paid_amount' => 'integer',
            'total_hpp' => 'integer',
            'total_profit' => 'integer',
            'is_debt' => 'boolean',
            'debt_paid' => 'boolean',
            'debt_paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'sold_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PhysicalSaleItem::class, 'physical_sale_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'payment_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
