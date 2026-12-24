<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * An administrator's own details: their name, and the phone number they sign in with.
 * Only ever the signed-in person's; other people are changed on the Workers page.
 */
class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('manage');

        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
        ], [
            'name.required' => 'Enter your name.',
            'name.max' => 'Use a shorter name, up to 120 letters.',
            'phone.required' => 'Enter your phone number.',
            'phone.max' => "That doesn't look like a phone number. Type it like 0241234567.",
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => "That doesn't look like a phone number. Type it like 0241234567."]);
        }

        // The number is how they sign in, so someone holding their unlocked phone can't move the account to another one.
        if ($phone !== $user->phone) {
            $request->validate(['current_password' => ['required', 'string', 'current_password']], [
                'current_password.required' => 'Enter your password to change the number you sign in with.',
                'current_password.current_password' => "That isn't your password.",
            ]);
            if (User::where('phone', $phone)->whereKeyNot($user->id)->exists()) {
                throw self::taken($phone);
            }
        }

        try {
            $user->forceFill(['name' => $data['name'], 'phone' => $phone])->save();
        } catch (UniqueConstraintViolationException) {
            // Someone was given the same number at the same moment.
            throw self::taken($phone);
        }

        return response()->json(['user' => AuthController::userPayload($user)]);
    }

    private static function taken(string $phone): ValidationException
    {
        return ValidationException::withMessages(['phone' => 'Someone else signs in with '.PhoneNumber::display($phone).'.']);
    }
}
