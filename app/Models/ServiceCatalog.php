<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceCatalog extends CamelCaseModel
{
    protected function casts(): array
    {
        return [
            'default_admin_bank' => 'integer',
            'default_admin_agent' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(AdminFeeTier::class, 'service_catalog_id');
    }
}
