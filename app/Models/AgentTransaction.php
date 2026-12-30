<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentTransaction extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'nominal' => 'integer',
            'admin_bank' => 'integer',
            'admin_agent' => 'integer',
            'gross_fee' => 'integer',
            'net_profit' => 'integer',
            'customer_total' => 'integer',
            'is_custom_fee' => 'boolean',
            'is_debt' => 'boolean',
            'debt_paid' => 'boolean',
            'debt_paid_at' => 'datetime',
            'cash_pending' => 'boolean',
            'cash_taken_at' => 'datetime',
            'voided_at' => 'datetime',
            'transacted_at' => 'datetime',
        ];
    }

    public function serviceCatalog(): BelongsTo
    {
        return $this->belongsTo(ServiceCatalog::class, 'service_catalog_id');
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'source_account_id');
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
