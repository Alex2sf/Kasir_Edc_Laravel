<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PermissionMiddleware
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission($permission)) {
            return response()->json([
                'message' => 'Akses ditolak: role Anda tidak memiliki izin untuk fitur ini',
            ], 403);
        }

        return $next($request);
    }
}
