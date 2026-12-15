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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Handles dual-mode Sanctum authentication (first-party SPA sessions and bearer tokens).
 */
class AuthController extends Controller
{
    /**
     * Register a new author account and establish a session or Sanctum access token.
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

        return ApiResponse::successResponse(
            $this->issueAuthPayload($request, $user),
            null,
            201
        );
    }

    /**
     * Authenticate a user with email and password and establish a session or Sanctum token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return ApiResponse::errorResponse('Invalid credentials.', 401);
        }

        return ApiResponse::successResponse(
            $this->issueAuthPayload($request, $user)
        );
    }

    /**
     * Invalidate the stateful SPA session and/or revoke the current Sanctum access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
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

    /**
     * Establish a stateful web session for first-party SPA callers or issue a Sanctum bearer token.
     *
     * @return array{user: UserResource, token: string|null}
     */
    private function issueAuthPayload(Request $request, User $user): array
    {
        if (EnsureFrontendRequestsAreStateful::fromFrontend($request) && $request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return [
                'user' => UserResource::make($user),
                'token' => null,
            ];
        }

        return [
            'user' => UserResource::make($user),
            'token' => $user->createToken('spa-auth')->plainTextToken,
        ];
    }
}
