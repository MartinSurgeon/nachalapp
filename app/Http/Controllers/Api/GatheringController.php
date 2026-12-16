<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gathering;
use App\Models\Member;
use App\Models\Ministry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Taking attendance. Anyone signed in (workers too) can start a list and mark
 * people present, offline included. Phones send only the marks they changed,
 * so two ushers marking the same service on different phones don't undo each other.
 */
class GatheringController extends Controller
{
    public function upsert(Request $request, string $id): JsonResponse
    {
        Gate::authorize('take_attendance');

        $data = $request->validate([
            // The title, date and ministry are sent when the list was started or changed on the phone;
            // the visitor count only when it was changed there, so phones don't reset each other's count.
            'details_sent' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:80'],
            'held_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:tomorrow'],
            'ministry_id' => ['nullable', 'integer'],
            'visitor_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'marks' => ['nullable', 'array', 'max:5000'],
            'marks.*.member_id' => ['required', 'uuid'],
            'marks.*.present' => ['required', 'boolean'],
        ], [
            'held_on.before_or_equal' => 'Attendance can\'t be taken for a future date.',
        ]);

        $user = $request->user();
        $gathering = Gathering::withTrashed()->find($id);
        $created = $gathering === null;
        $detailsSent = $request->boolean('details_sent');

        // A leader takes attendance at services and at their own ministries' meetings.
        $led = $user->seesEveryone() ? null : $user->ledMinistryIds();
        if ($led !== null && $gathering?->ministry_id && ! in_array((int) $gathering->ministry_id, $led, true)) {
            abort(403, "This meeting belongs to a ministry you don't lead.");
        }

        if ($created || $detailsSent) {
            foreach (['title', 'held_on'] as $field) {
                if (blank($data[$field] ?? null)) {
                    throw ValidationException::withMessages([$field => 'Give the service or meeting a name and a date.']);
                }
            }
        }

        $gathering = DB::transaction(function () use ($request, $data, $gathering, $id, $detailsSent, $user, $led) {
            if ($gathering === null) {
                $gathering = new Gathering;
                $gathering->id = $id;
                $gathering->visitor_count = 0;
                $gathering->created_by = $request->user()->id;
            } elseif ($gathering->trashed()) {
                // Marked on a phone that was offline while it was deleted: keep the marks.
                $gathering->deleted_at = null;
            }

            if ($gathering->exists === false || $detailsSent) {
                $ministryId = $data['ministry_id'] ?? null;
                $gathering->fill([
                    'title' => trim($data['title']),
                    'held_on' => $data['held_on'],
                    'ministry_id' => $ministryId && Ministry::whereKey($ministryId)->exists()
                        && ($led === null || in_array((int) $ministryId, $led, true)) ? $ministryId : null,
                ]);
            }
            if (isset($data['visitor_count'])) {
                $gathering->visitor_count = $data['visitor_count'];
            }

            $gathering->updated_by = $request->user()->id;
            $gathering->updated_at = now();
            $gathering->save();

            // A leader marks only their own members; anyone else's marks stay as they were.
            $marks = collect($data['marks'] ?? [])->keyBy('member_id')
                ->filter(fn ($mark, $memberId) => $user->canSeeMember($memberId));
            $present = $marks->filter(fn ($mark) => $mark['present'])->keys();
            $absent = $marks->reject(fn ($mark) => $mark['present'])->keys();

            if ($absent->isNotEmpty()) {
                DB::table('gathering_member')->where('gathering_id', $id)->whereIn('member_id', $absent)->delete();
            }
            if ($present->isNotEmpty()) {
                // Ignore anyone deleted from the directory while the phone was offline.
                $known = Member::whereIn('id', $present)->pluck('id');
                DB::table('gathering_member')->insertOrIgnore(
                    $known->map(fn ($memberId) => ['gathering_id' => $id, 'member_id' => $memberId])->all(),
                );
            }

            return $gathering;
        });

        $present = Gathering::presentIds(collect([$gathering->id]))->get($gathering->id, []);
        $present = array_values(array_filter($present, fn ($memberId) => $user->canSeeMember($memberId)));

        return response()->json(['gathering' => $gathering->toSyncArray($present)], $created ? 201 : 200);
    }

    public function destroy(string $id): Response
    {
        Gate::authorize('manage');

        $gathering = Gathering::find($id);
        if ($gathering) {
            DB::transaction(function () use ($gathering) {
                DB::table('gathering_member')->where('gathering_id', $gathering->id)->delete();
                $gathering->delete();
            });
        }

        return response()->noContent();
    }
}
