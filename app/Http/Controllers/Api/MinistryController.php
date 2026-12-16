<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Ministry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MinistryController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage_ministries');

        $ministry = Ministry::create($this->validated($request));

        return response()->json(['ministry' => $ministry->toSyncArray()], 201);
    }

    public function update(Request $request, Ministry $ministry): JsonResponse
    {
        Gate::authorize('manage_ministries');

        $ministry->update($this->validated($request, $ministry));

        return response()->json(['ministry' => $ministry->toSyncArray()]);
    }

    public function destroy(Ministry $ministry): Response
    {
        Gate::authorize('manage');

        DB::transaction(function () use ($ministry) {
            $memberIds = $ministry->members()->pluck('members.id');
            $ministry->members()->detach();
            // Its leaders stop leading it (and stop seeing its members on their next sync).
            $ministry->leaders()->detach();
            // Members changed too: bump them so phones drop the ministry from each person.
            Member::whereIn('id', $memberIds)->update(['updated_at' => now()]);
            $ministry->delete();
        });

        return response()->noContent();
    }

    private function validated(Request $request, ?Ministry $ignore = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                Rule::unique('ministries', 'name')->whereNull('deleted_at')->ignore($ignore?->id),
            ],
        ], [
            'name.unique' => 'There is already a ministry with that name.',
        ]);
    }
}
