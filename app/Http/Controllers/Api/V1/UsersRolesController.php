<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ApiToken;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UsersRolesController
{
    public function listRoles(): JsonResponse
    {
        $roles = Role::withCount('users')
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $r) => array_merge($r->toArray(), [
                'usersCount' => (int) $r->users_count,
            ]));

        return response()->json($roles);
    }

    public function createRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'canEditBalance' => ['nullable', 'boolean'],
            'canManageTariffs' => ['nullable', 'boolean'],
            'canVoidTransactions' => ['nullable', 'boolean'],
            'canManageProducts' => ['nullable', 'boolean'],
            'canManageUsers' => ['nullable', 'boolean'],
        ]);

        $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', trim($data['code'])) ?? '');
        if ($code === '') {
            throw new BadRequestHttpException('Kode role tidak valid');
        }
        if (Role::where('code', $code)->exists()) {
            throw new ConflictHttpException("Kode role {$code} sudah terdaftar");
        }

        $role = Role::create([
            'code' => $code,
            'name' => trim($data['name']),
            'description' => ! empty($data['description']) ? trim($data['description']) : null,
            'is_system' => false,
            'can_edit_balance' => (bool) ($data['canEditBalance'] ?? false),
            'can_manage_tariffs' => (bool) ($data['canManageTariffs'] ?? false),
            'can_void_transactions' => (bool) ($data['canVoidTransactions'] ?? false),
            'can_manage_products' => (bool) ($data['canManageProducts'] ?? false),
            'can_manage_users' => (bool) ($data['canManageUsers'] ?? false),
        ]);

        return response()->json($role, 201);
    }

    public function updateRole(Request $request, string $id): JsonResponse
    {
        $role = Role::find($id);
        if (! $role) {
            throw new NotFoundHttpException('Role tidak ditemukan');
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'canEditBalance' => ['sometimes', 'boolean'],
            'canManageTariffs' => ['sometimes', 'boolean'],
            'canVoidTransactions' => ['sometimes', 'boolean'],
            'canManageProducts' => ['sometimes', 'boolean'],
            'canManageUsers' => ['sometimes', 'boolean'],
        ]);

        if ($role->code === 'OWNER' && array_key_exists('canManageUsers', $data) && ! $data['canManageUsers']) {
            throw new BadRequestHttpException('Role OWNER tidak boleh kehilangan akses manajemen user');
        }

        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = trim($data['name']);
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'] !== null ? trim($data['description']) : null;
        }
        if (array_key_exists('canEditBalance', $data)) {
            $updates['can_edit_balance'] = (bool) $data['canEditBalance'];
        }
        if (array_key_exists('canManageTariffs', $data)) {
            $updates['can_manage_tariffs'] = (bool) $data['canManageTariffs'];
        }
        if (array_key_exists('canVoidTransactions', $data)) {
            $updates['can_void_transactions'] = (bool) $data['canVoidTransactions'];
        }
        if (array_key_exists('canManageProducts', $data)) {
            $updates['can_manage_products'] = (bool) $data['canManageProducts'];
        }
        if (array_key_exists('canManageUsers', $data)) {
            $updates['can_manage_users'] = (bool) $data['canManageUsers'];
        }

        $role->update($updates);

        return response()->json($role);
    }

    public function deleteRole(string $id): JsonResponse
    {
        $role = Role::withCount('users')->find($id);
        if (! $role) {
            throw new NotFoundHttpException('Role tidak ditemukan');
        }
        if ($role->is_system) {
            throw new BadRequestHttpException('Role sistem bawaan tidak dapat dihapus');
        }
        if ($role->users_count > 0) {
            throw new BadRequestHttpException('Role masih digunakan oleh user aktif, pindahkan role user terlebih dahulu');
        }

        $role->delete();

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    public function listUsers(): JsonResponse
    {
        $users = User::with('roleRelation')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => array_merge($u->toAuthPayload(), [
                'createdAt' => $u->created_at?->toISOString(),
            ]));

        return response()->json($users);
    }

    public function createUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'min:4'],
            'roleId' => ['required', 'uuid'],
            'pin' => ['nullable', 'string', 'min:4', 'max:12'],
        ]);

        $username = strtolower(trim($data['username']));
        if (! preg_match('/^[a-z0-9._-]+$/', $username)) {
            throw new BadRequestHttpException('Username hanya boleh berisi huruf kecil, angka, titik, strip, atau garis bawah');
        }
        if (User::where('username', $username)->exists()) {
            throw new ConflictHttpException("Username {$username} sudah digunakan");
        }

        $role = Role::find($data['roleId']);
        if (! $role) {
            throw new NotFoundHttpException('Role tidak ditemukan');
        }

        $pin = isset($data['pin']) && trim($data['pin']) !== '' ? trim($data['pin']) : null;

        $user = User::create([
            'username' => $username,
            'name' => trim($data['name']),
            'password_hash' => Hash::make($data['password']),
            'role' => $role->code,
            'role_id' => $role->id,
            'owner_pin_hash' => $pin ? Hash::make($pin) : null,
            'is_active' => true,
        ]);

        $user->load('roleRelation');

        return response()->json($user->toAuthPayload(), 201);
    }

    public function updateUser(Request $request, string $id): JsonResponse
    {
        $target = User::with('roleRelation')->find($id);
        if (! $target) {
            throw new NotFoundHttpException('User tidak ditemukan');
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'roleId' => ['sometimes', 'uuid'],
            'password' => ['nullable', 'string', 'min:4'],
            'pin' => ['nullable', 'string', 'max:12'],
            'clearPin' => ['nullable', 'boolean'],
            'isActive' => ['sometimes', 'boolean'],
        ]);

        if ($request->user()->id === $target->id && array_key_exists('isActive', $data) && ! $data['isActive']) {
            throw new BadRequestHttpException('Anda tidak dapat menonaktifkan akun Anda sendiri yang sedang login');
        }

        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = trim($data['name']);
        }
        if (array_key_exists('roleId', $data)) {
            $role = Role::find($data['roleId']);
            if (! $role) {
                throw new NotFoundHttpException('Role tidak ditemukan');
            }
            if ($request->user()->id === $target->id && ! $role->can_manage_users && $role->code !== 'OWNER') {
                throw new BadRequestHttpException('Anda tidak dapat mencabut hak manajemen user dari akun Anda sendiri');
            }
            $updates['role_id'] = $role->id;
            $updates['role'] = $role->code;
        }
        if (! empty($data['password'])) {
            $updates['password_hash'] = Hash::make($data['password']);
        }
        if (! empty($data['clearPin'])) {
            $updates['owner_pin_hash'] = null;
        } elseif (! empty($data['pin']) && trim($data['pin']) !== '') {
            if (strlen(trim($data['pin'])) < 4) {
                throw new BadRequestHttpException('PIN minimal 4 karakter');
            }
            $updates['owner_pin_hash'] = Hash::make(trim($data['pin']));
        }
        if (array_key_exists('isActive', $data)) {
            $updates['is_active'] = (bool) $data['isActive'];
            if (! $data['isActive']) {
                ApiToken::where('user_id', $target->id)->delete();
            }
        }

        $target->update($updates);
        $target->load('roleRelation');

        return response()->json($target->toAuthPayload());
    }
}
