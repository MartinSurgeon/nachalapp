<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Member;
use App\Support\Areas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The list of areas where members live. Workers allowed to manage ministries and titles may add,
 * rename and merge areas (merging keeps everyone, in the other area); only administrators delete one.
 *
 * Each member's record also keeps the area's name in "location", for phones still on an older
 * version of the app, so renaming and merging update it too.
 */
class AreaController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage_ministries');

        $area = Area::create(['name' => $this->validatedName($request)]);

        return response()->json(['area' => $area->toSyncArray()], 201);
    }

    public function update(Request $request, Area $area): JsonResponse
    {
        Gate::authorize('manage_ministries');
        $name = $this->validatedName($request, $area);

        DB::transaction(function () use ($area, $name) {
            $area->update(['name' => $name]);
            Member::withTrashed()->where('area_id', $area->id)->update(['location' => $name, 'updated_at' => now()]);
        });

        return response()->json(['area' => $area->toSyncArray()]);
    }

    /**
     * Two areas that are really one place ("Adenta" and "Adentan"): everyone in this one moves into
     * the other, and this one comes off the list. Sending it twice is harmless.
     */
    public function merge(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage_ministries');
        $data = $request->validate(['into' => ['required', 'integer']], ['into.required' => 'Choose the area to merge into.']);

        $area = Area::withTrashed()->find($id);
        $into = Areas::resolve($data['into']);
        if ($area?->trashed() && $area->merged_into_id) {
            // Already merged: answer with where it went.
            return response()->json(['area' => Areas::resolve($area->id)?->toSyncArray()]);
        }
        if ($area === null || $area->trashed()) {
            abort(404, 'That area is no longer in the list.');
        }
        if ($into === null || $into->is($area)) {
            throw ValidationException::withMessages(['into' => 'Choose another area to merge into.']);
        }

        DB::transaction(function () use ($area, $into) {
            Member::withTrashed()->where('area_id', $area->id)
                ->update(['area_id' => $into->id, 'location' => $into->name, 'updated_at' => now()]);
            // Areas merged into this one earlier now point straight at the new one.
            Area::onlyTrashed()->where('merged_into_id', $area->id)->update(['merged_into_id' => $into->id]);
            $area->forceFill(['merged_into_id' => $into->id])->save();
            $area->delete();
        });

        return response()->json(['area' => $into->toSyncArray()]);
    }

    public function destroy(string $id): Response
    {
        Gate::authorize('manage');

        // Already gone counts as success, so a retried delete doesn't get stuck.
        $area = Area::find($id);
        if ($area) {
            DB::transaction(function () use ($area) {
                // The people stay in the directory; only the area goes.
                Member::withTrashed()->where('area_id', $area->id)
                    ->update(['area_id' => null, 'location' => null, 'updated_at' => now()]);
                $area->delete();
            });
        }

        return response()->noContent();
    }

    private function validatedName(Request $request, ?Area $ignore = null): string
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']], [
            'name.required' => 'Type the name of the area, like Adenta.',
            'name.max' => 'Keep the name to 80 characters or fewer.',
        ]);

        $name = Areas::tidy($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Type the name of the area, like Adenta.']);
        }

        $same = Areas::findByName($name);
        if ($same && ! $same->is($ignore)) {
            throw ValidationException::withMessages(['name' => "{$same->name} is already in the list."]);
        }

        return $name;
    }
}
