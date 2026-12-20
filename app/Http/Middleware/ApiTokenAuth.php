<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        if (! $plain) {
            return response()->json(['message' => 'Token autentikasi tidak ditemukan'], 401);
        }

        $hash = hash('sha256', $plain);
        $token = ApiToken::with('user.roleRelation')->where('token_hash', $hash)->first();

        if (! $token || ! $token->user || ! $token->user->is_active) {
            return response()->json(['message' => 'Sesi tidak valid atau akun nonaktif'], 401);
        }

        if ($token->expires_at && $token->expires_at->isPast()) {
            $token->delete();

            return response()->json(['message' => 'Sesi telah kedaluwarsa, silakan login ulang'], 401);
        }

        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        Auth::setUser($token->user);
        $request->setUserResolver(fn () => $token->user);

        return $next($request);
    }
}
