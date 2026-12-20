<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use HasUuids;

    public static $snakeAttributes = false;

    protected $guarded = [];

    protected $hidden = [
        'password_hash',
        'owner_pin_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function roleRelation(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function hasPermission(string $permissionColumn): bool
    {
        if ($this->role === 'OWNER') {
            return true;
        }

        $roleModel = $this->relationLoaded('roleRelation')
            ? $this->roleRelation
            : $this->roleRelation()->first();

        if ($roleModel) {
            return (bool) ($roleModel->{$permissionColumn} ?? false);
        }

        if ($this->role === 'ADMIN_SALDO') {
            return in_array($permissionColumn, [
                'can_edit_balance',
                'can_void_transactions',
                'can_manage_products',
            ], true);
        }

        return false;
    }

    public function permissionsArray(): array
    {
        $roleModel = $this->relationLoaded('roleRelation')
            ? $this->roleRelation
            : $this->roleRelation()->first();

        return [
            'canEditBalance' => $this->hasPermission('can_edit_balance'),
            'canManageTariffs' => $this->hasPermission('can_manage_tariffs'),
            'canVoidTransactions' => $this->hasPermission('can_void_transactions'),
            'canManageProducts' => $this->hasPermission('can_manage_products'),
            'canManageUsers' => $this->hasPermission('can_manage_users'),
            'roleName' => $roleModel?->name ?? $this->role,
        ];
    }

    public function toAuthPayload(): array
    {
        $perms = $this->permissionsArray();

        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'role' => $this->role,
            'roleId' => $this->role_id,
            'roleName' => $perms['roleName'],
            'hasPin' => ! empty($this->owner_pin_hash),
            'isActive' => (bool) $this->is_active,
            'permissions' => [
                'canEditBalance' => $perms['canEditBalance'],
                'canManageTariffs' => $perms['canManageTariffs'],
                'canVoidTransactions' => $perms['canVoidTransactions'],
                'canManageProducts' => $perms['canManageProducts'],
                'canManageUsers' => $perms['canManageUsers'],
            ],
        ];
    }

    public function attributesToArray(): array
    {
        $raw = parent::attributesToArray();
        $camel = [];
        foreach ($raw as $key => $value) {
            $camel[Str::camel($key)] = $value;
        }

        return $camel;
    }
}
