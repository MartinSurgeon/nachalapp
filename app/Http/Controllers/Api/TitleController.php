<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Title;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Titles (Bishop, Reverend…). Workers allowed to manage ministries may add and rename them;
 * only administrators delete them, as with ministries.
 */
class TitleController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage_ministries');

        $title = Title::create($this->validated($request));

        return response()->json(['title' => $title->toSyncArray()], 201);
    }

    public function update(Request $request, Title $title): JsonResponse
    {
        Gate::authorize('manage_ministries');

        $title->update($this->validated($request, $title));
        // The short form shows in front of each holder's name, so their phones need to hear about it.
        $title->members()->update(['updated_at' => now()]);

        return response()->json(['title' => $title->toSyncArray()]);
    }

    public function destroy(Title $title): Response
    {
        Gate::authorize('manage');

        DB::transaction(function () use ($title) {
            // The people keep their place in the directory; only the title goes.
            Member::where('title_id', $title->id)->update(['title_id' => null, 'updated_at' => now()]);
            $title->delete();
        });

        return response()->noContent();
    }

    private function validated(Request $request, ?Title $ignore = null): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:40',
                Rule::unique('titles', 'name')->whereNull('deleted_at')->ignore($ignore?->id),
            ],
            'short_name' => ['nullable', 'string', 'max:12'],
        ], [
            'name.unique' => 'There is already a title with that name.',
            'short_name.max' => 'Keep the short form to 12 characters or fewer, like Rev.',
        ]);

        return [
            'name' => trim($data['name']),
            'short_name' => filled($data['short_name'] ?? null) ? trim($data['short_name']) : null,
        ];
    }
}
