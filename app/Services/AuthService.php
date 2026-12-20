<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class AuthService
{
    public function login(string $username, string $password): array
    {
        $user = User::with('roleRelation')
            ->where('username', strtolower(trim($username)))
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($password, $user->password_hash)) {
            throw new UnauthorizedHttpException('Bearer', 'Username atau password salah');
        }

        $plainToken = Str::random(64);
        ApiToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
            'last_used_at' => now(),
        ]);

        return [
            'accessToken' => $plainToken,
            'user' => $user->toAuthPayload(),
        ];
    }

    /**
     * Verifies an authorization PIN against active users who hold the required permission
     * (defaults to Owner / Admin Saldo accounts that have a PIN set).
     */
    public function verifyOwnerPin(string $pin, ?string $requiredPermission = null): bool
    {
        $candidates = User::with('roleRelation')
            ->where('is_active', true)
            ->whereNotNull('owner_pin_hash')
            ->get();

        foreach ($candidates as $candidate) {
            $allowed = $requiredPermission
                ? $candidate->hasPermission($requiredPermission)
                : ($candidate->role === 'OWNER' || $candidate->hasPermission('can_edit_balance') || $candidate->hasPermission('can_void_transactions'));

            if ($allowed && $candidate->owner_pin_hash && Hash::check($pin, $candidate->owner_pin_hash)) {
                return true;
            }
        }

        return false;
    }
}
