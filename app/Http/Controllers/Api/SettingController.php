<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Church-wide choices an administrator makes in the app. Phones get them with every sync
 * (in options), so a change reaches everyone within a minute or so.
 */
class SettingController extends Controller
{
    /** Whether the member form asks for the year of birth, or only the day and month. */
    public function birthYear(Request $request): JsonResponse
    {
        Gate::authorize('manage');
        $data = $request->validate(['ask' => ['required', 'boolean']]);
        Setting::write('birth_year', ['ask' => (bool) $data['ask']]);

        return response()->json(['birth_year' => Setting::asksBirthYear()]);
    }
}
