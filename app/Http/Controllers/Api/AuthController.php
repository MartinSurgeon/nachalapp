<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Only phone numbers an administrator has added can sign in. New workers sign in
 * with the one-time code the administrator gives them, then choose a password.
 */
class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_SECONDS = 600;

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string'],
        ], [
            'phone.required' => 'Enter your phone number.',
        ]);

        $phone = PhoneNumber::normalize($request->input('phone'));

        // Limit guesses per number, so a sign-in code can't be found by trying them all.
        $key = 'login:'.($phone ?? $request->ip());
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'phone' => "Too many attempts for this number. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.',
            ])->status(429);
        }

        $signedIn = $phone !== null && Auth::attempt(
            ['phone' => $phone, 'password' => $request->input('password')],
            $request->boolean('remember', true),
        );

        if (! $signedIn) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            throw ValidationException::withMessages([
                'phone' => "That phone number and password don't match. Check them and try again.",
            ]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return response()->json(['user' => self::userPayload($request->user())]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => self::userPayload($request->user())]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public static function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'phone_display' => PhoneNumber::display($user->phone),
            'role' => $user->role,
            'role_label' => config("nachal.roles.{$user->role}", $user->role),
            'can_manage' => $user->isAdmin(),
            'can' => $user->abilities(),
            // A ministry leader sees only the members of the ministries they lead.
            'scoped' => $user->isLeader(),
            'ministry_ids' => $user->isLeader() ? $user->ledMinistryIds() : [],
            'ministry_names' => $user->isLeader() ? $user->ledMinistries()->orderBy('name')->pluck('name')->all() : [],
            'must_set_password' => (bool) $user->must_set_password,
        ];
    }
}
