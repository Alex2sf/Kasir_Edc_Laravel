<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class AuthController
{
    public function __construct(private readonly AuthService $authService) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        try {
            $result = $this->authService->login($data['username'], $data['password']);

            return response()->json($result);
        } catch (UnauthorizedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 401);
        }
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->toAuthPayload());
    }

    public function verifyOwnerPin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'string'],
        ]);

        return response()->json([
            'valid' => $this->authService->verifyOwnerPin($data['pin']),
        ]);
    }
}
