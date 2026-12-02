<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Users\Http\Requests\LoginRequest;
use App\Modules\Users\Http\Requests\RegisterRequest;
use App\Modules\Users\Models\User;
use App\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = new User($request->validated());
        $user->role = User::ROLE_CUSTOMER;
        $user->save();

        Log::info('User registered', ['event' => 'auth.registered', 'user_id' => $user->id]);

        return $this->tokenResponse(auth('api')->login($user), $user, 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $token = auth('api')->attempt($request->validated());

        if (! $token) {
            Log::warning('Authentication failed', [
                'event' => 'auth.login_failed',
                'email' => (string) $request->input('email'),
            ]);
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.');
        }

        $user = auth('api')->user();
        Log::info('Authentication succeeded', [
            'event' => 'auth.login_succeeded',
            'user_id' => $user->id,
            'role' => $user->role,
        ]);

        return $this->tokenResponse($token, $user);
    }

    public function me(): JsonResponse
    {
        return response()->json(['data' => $this->userData(auth('api')->user())]);
    }

    public function refresh(): JsonResponse
    {
        return $this->tokenResponse(auth('api')->refresh(), auth('api')->user());
    }

    public function logout(): JsonResponse
    {
        auth('api')->logout();
        return response()->json(null, 204);
    }

    private function tokenResponse(string $token, User $user, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => [
                'access_token' => $token,
                'token_type' => 'Bearer',
                'expires_in' => auth('api')->factory()->getTTL() * 60,
                'user' => $this->userData($user),
            ],
        ], $status);
    }

    private function userData(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role];
    }
}
