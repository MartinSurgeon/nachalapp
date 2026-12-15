<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PasswordController extends Controller
{
    /**
     * Choose a password (first sign-in with a code) or change it.
     * Changing it needs the current password; choosing the first one doesn't.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = ['password' => ['required', 'string', 'min:8', 'confirmed']];
        if (! $user->must_set_password) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $request->validate($rules, [
            'password.required' => 'Enter a new password.',
            'password.min' => 'Use at least 8 characters.',
            'password.confirmed' => "The two passwords don't match.",
            'current_password.required' => 'Enter your current password.',
            'current_password.current_password' => "That isn't your current password.",
        ]);

        $user->forceFill([
            'password' => $request->input('password'),
            'must_set_password' => false,
        ])->save();

        // Sign out every other phone; this one stays signed in.
        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        return response()->json(['user' => AuthController::userPayload($user)]);
    }
}
