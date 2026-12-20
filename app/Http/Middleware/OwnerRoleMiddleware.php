<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OwnerRoleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->role !== 'OWNER') {
            return response()->json([
                'message' => 'Akses ditolak: fitur ini khusus role OWNER',
            ], 403);
        }

        return $next($request);
    }
}
