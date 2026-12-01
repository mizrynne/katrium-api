<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use App\Http\Resources\Api\V1\AuthUserResource;
use Illuminate\Support\Facades\Log;

class GoogleAuthController extends Controller
{
    /**
     * Start Google OAuth
     *
     * Returns the Google consent-screen URL. The SPA should navigate the browser to `url`.
     *
     * @unauthenticated
     */
    public function redirectToGoogle(): JsonResponse
    {
        $url = Socialite::driver('google')
            ->stateless()
            ->redirect()
            ->getTargetUrl();

        return response()->json(['url' => $url]);
    }

    /**
     * Complete Google OAuth and issue a token
     *
     * Exchanges the Google `code` for a profile and signs in **only** pre-provisioned users
     * (created by a Superadmin). Any previous Sanctum tokens for the user are revoked and a
     * new Bearer token is returned. Responds `403` when the email is not whitelisted and `422`
     * when Google rejects the code.
     *
     * @unauthenticated
     */
    public function handleGoogleCallback(Request $request): JsonResponse
    {
        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (\Exception $e) {
            Log::warning('Google OAuth callback failed.', ['exception' => $e::class, 'message' => $e->getMessage()]);
        
            return response()->json(['message' => 'Failed to authenticate with Google.'], 422);
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $googleUser->getEmail())])
            ->first();

        if (! $user) {
            return response()->json([
                'message' => 'Access denied',
            ], 403);
        }

        if ($user->google_id) {
            if ($user->is_active == false) {
                return response()->json([
                    'message' => 'Access denied',
                ], 403);
            }
        }

        $user->update([
            'google_id' => $googleUser->getId(),
            'avatar' => $googleUser->getAvatar(),
            'name' => $googleUser->getName(),
            'is_active' => true,
        ]);

        $user->tokens()->delete();
        $token = $user->createToken('katrium_token')->plainTextToken;

        /** @var list<string> $roles */
        $roles = $user->roles_list;
        /** @var list<string> $permissions */
        $permissions = $user->permissions_list;

        return response()->json([
            'token' => $token,
            'user' => new AuthUserResource($user)
        ]);
    }

    /**
     * Get the current user
     *
     * Roles plus the fully-resolved permission list (role permissions + direct overrides).
     * The frontend uses this to drive route guards and UI visibility.
     */
    /**
     * Get the current user
     *
     * Roles plus the fully-resolved permission list (role permissions + direct overrides).
     * The frontend uses this to drive route guards and UI visibility.
     */
    public function me(Request $request): AuthUserResource
    {
        return new AuthUserResource($request->user());
    }

    /**
     * Sign out
     *
     * Revokes the Bearer token used for this request.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }
}