<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends CamelCaseModel
{
    public const PERMISSION_COLUMNS = [
        'can_edit_balance',
        'can_manage_tariffs',
        'can_void_transactions',
        'can_manage_products',
        'can_manage_users',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'can_edit_balance' => 'boolean',
            'can_manage_tariffs' => 'boolean',
            'can_void_transactions' => 'boolean',
            'can_manage_products' => 'boolean',
            'can_manage_users' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }
}
