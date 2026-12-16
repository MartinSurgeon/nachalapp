<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\MemberNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Follow-up notes: "Called Ama on Tuesday: she's been sick, will come on Sunday." Anyone who can
 * see the member can write one. Only the writer changes it; the writer or an administrator
 * removes it. A confidential note is for administrators and its writer only.
 *
 * Phones make the id themselves (a note can be written offline), so sending it twice is harmless.
 */
class NoteController extends Controller
{
    public function upsert(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'member_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:60'],
            'body' => ['nullable', 'string', 'max:2000'],
            'confidential' => ['nullable', 'boolean'],
            'contacted_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:2000-01-01'],
        ], [
            'contacted_on.before_or_equal' => "The date can't be in the future.",
            'reason.max' => 'Keep the reason short (60 letters at most).',
        ]);

        $reason = filled($data['reason'] ?? null) ? trim($data['reason']) : null;
        $body = filled($data['body'] ?? null) ? trim($data['body']) : null;
        if ($reason === null && $body === null) {
            throw ValidationException::withMessages(['body' => 'Choose a reason or write what happened.']);
        }

        $note = MemberNote::withTrashed()->find($id);
        if ($note?->trashed()) {
            // Removed on another phone while this one was offline: tell the phone to drop it too.
            return response()->json(['note' => $note->toTombstone()]);
        }
        if ($note && ($note->kind !== 'note' || (int) $note->user_id !== (int) $user->id)) {
            abort(403, 'Only the person who wrote a note can change it.');
        }

        $memberId = $note?->member_id ?? $data['member_id'];
        $member = Member::find($memberId);
        if ($member === null || ! $user->canSeeMember($member->id)) {
            abort(404, "This person isn't in your list any more.");
        }

        $note ??= tap(new MemberNote, function (MemberNote $n) use ($id, $member, $user) {
            $n->id = $id;
            $n->member_id = $member->id;
            $n->user_id = $user->id;
            $n->kind = 'note';
        });
        $created = ! $note->exists;

        $note->fill([
            'reason' => $reason,
            'body' => $body,
            'confidential' => $request->boolean('confidential'),
            'contacted_on' => $data['contacted_on'] ?? $note->contacted_on?->format('Y-m-d') ?? now()->toDateString(),
        ]);
        $note->author_name = $user->name;
        $note->updated_at = now();
        $note->save();

        return response()->json(['note' => $note->toSyncArray()], $created ? 201 : 200);
    }

    public function destroy(Request $request, string $id): Response
    {
        $user = $request->user();
        $note = MemberNote::find($id);

        // Already gone counts as success, so a retried delete does not get stuck.
        if ($note) {
            if (! $user->isAdmin() && (int) $note->user_id !== (int) $user->id) {
                abort(403, 'Only the person who wrote a note, or an administrator, can remove it.');
            }
            $note->delete();
        }

        return response()->noContent();
    }
}
