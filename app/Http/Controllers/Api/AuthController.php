<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Handles Sanctum token-based authentication endpoints.
 */
class AuthController extends Controller
{
    /**
     * Register a new author account and issue a Sanctum personal access token.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);
        $user->role = User::ROLE_AUTHOR;
        $user->save();

        $token = $user->createToken('spa-auth')->plainTextToken;

        return ApiResponse::successResponse([
            'user' => UserResource::make($user),
            'token' => $token,
        ], null, 201);
    }

    /**
     * Authenticate a user with email and password and issue a fresh Sanctum token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return ApiResponse::errorResponse('Invalid credentials.', 401);
        }

        $token = $user->createToken('spa-auth')->plainTextToken;

        return ApiResponse::successResponse([
            'user' => UserResource::make($user),
            'token' => $token,
        ]);
    }

    /**
     * Revoke the current Sanctum personal access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return ApiResponse::successResponse([
            'message' => 'Logged out successfully.',
        ]);
    }

    /**
     * Return the currently authenticated user profile.
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::successResponse([
            'user' => UserResource::make($request->user()),
        ]);
    }
}
