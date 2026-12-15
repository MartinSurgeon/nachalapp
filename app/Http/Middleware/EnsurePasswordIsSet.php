<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone who signed in with a one-time code must choose a password before
 * they can see the directory.
 */
class EnsurePasswordIsSet
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_set_password) {
            return response()->json([
                'message' => 'Choose a password before you continue.',
                'reason' => 'password_required',
            ], 403);
        }

        return $next($request);
    }
}
