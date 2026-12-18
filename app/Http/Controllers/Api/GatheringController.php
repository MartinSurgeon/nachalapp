<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gathering;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\User;
use App\Support\PhoneClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Taking attendance, offline included. Who may mark a list:
 *  - a service or church's list: its ushers (or its church's), chosen by an administrator;
 *  - a ministry's meeting: the leaders of that ministry who may take attendance;
 *  - anything else (a one-off event, or a list from before services): administrators.
 * Administrators may mark every list.
 *
 * Phones send only the marks they changed, so ushers on different phones add up. Each mark
 * remembers who made it. Undoing a tap removes only your own mark, unless your phone had
 * already shown that someone else marked the person, so a mistaken tap and undo on a phone
 * that hasn't caught up can't remove another usher's mark. Each phone sends its own visitor
 * count, and the list's count is their sum.
 *
 * A service with set times can be marked from an hour before it starts until it ends. After
 * that, administrators and people allowed to keep lists open can keep it open longer. Phones
 * say when each tap happened, so marks made during the service count even if they upload later;
 * marks made after it closed are left out, and the reply says how many ("late").
 */
class GatheringController extends Controller
{
    public function upsert(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            // The title, date, ministry and service are sent when the list was started on the phone.
            'details_sent' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:80'],
            'held_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:tomorrow'],
            'ministry_id' => ['nullable', 'integer'],
            'service_id' => ['nullable', 'integer'],
            // This phone's own visitor count, only when it was changed there.
            'device_id' => ['nullable', 'string', 'max:40'],
            'visitors_mine' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            // The whole count, from phones on an older version of the app.
            'visitor_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'marks' => ['nullable', 'array', 'max:5000'],
            'marks.*.member_id' => ['required', 'uuid'],
            'marks.*.present' => ['required', 'boolean'],
            // Set when removing a mark the phone showed as someone else's.
            'marks.*.theirs' => ['nullable', 'boolean'],
            // When things happened, by the phone's clock, and when it sent them (see PhoneClock).
            'sent_at' => ['nullable', 'date'],
            'started_at' => ['nullable', 'date'],
            'marks.*.at' => ['nullable', 'date'],
            'visitors_at' => ['nullable', 'date'],
            // Keeping the list open after its service's end time: until when, and when that was chosen.
            'keep_open_until' => ['nullable', 'date'],
            'keep_open_at' => ['nullable', 'date'],
        ], [
            'held_on.before_or_equal' => 'Attendance can\'t be taken for a future date.',
        ]);

        $user = $request->user();
        $gathering = Gathering::withTrashed()->find($id);
        $created = $gathering === null;
        $detailsSent = $request->boolean('details_sent');

        if ($created || $detailsSent) {
            foreach (['title', 'held_on'] as $field) {
                if (blank($data[$field] ?? null)) {
                    throw ValidationException::withMessages([$field => 'Give the service or meeting a name and a date.']);
                }
            }
        }

        // What the list is of. Once started, a list stays a list of the same service or ministry.
        $service = null;
        $ministryId = null;
        if ($created) {
            if (filled($data['service_id'] ?? null)) {
                $service = Service::find($data['service_id']);
                if (! $service) {
                    abort(404, 'That service or church has been removed. Ask an administrator.');
                }
                if ($service->parts()->exists()) {
                    throw ValidationException::withMessages(['service_id' => "Choose one of {$service->name}'s parts: each has its own list."]);
                }
            } elseif (filled($data['ministry_id'] ?? null) && Ministry::whereKey($data['ministry_id'])->exists()) {
                $ministryId = (int) $data['ministry_id'];
            }
        } else {
            $service = $gathering->service;
            $ministryId = $gathering->ministry_id ? (int) $gathering->ministry_id : null;
        }

        self::authorizeMarking($user, $service, $ministryId);

        // Only a service with set times is held to them, and administrators never are.
        $clock = PhoneClock::from($data['sent_at'] ?? null);
        $timed = $service !== null && ! $user->isAdmin() && $clock->knowsTimes() && $service->schedule() !== null;
        $keepOpen = filled($data['keep_open_until'] ?? null) && self::canKeepOpen($user, $service);

        // A list can be started only while its service is open for marking, or by someone keeping it open.
        if ($created && $timed && ! $keepOpen && filled($data['started_at'] ?? null)
            && ! $service->isOnAt($data['held_on'], $clock->happened($data['started_at']))) {
            abort(403, self::notOpenMessage($service));
        }

        $late = 0;
        $gathering = DB::transaction(function () use ($data, $gathering, $id, $detailsSent, $user, $service, $ministryId, $clock, $timed, $keepOpen, &$late) {
            if ($gathering === null) {
                $gathering = new Gathering;
                $gathering->id = $id;
                $gathering->visitor_count = 0;
                $gathering->created_by = $user->id;
                $gathering->service_id = $service?->id;
                $gathering->ministry_id = $ministryId;
            } elseif ($gathering->trashed()) {
                // Marked on a phone that was offline while it was deleted: keep the marks.
                $gathering->deleted_at = null;
            }

            if ($gathering->exists === false || $detailsSent) {
                $gathering->fill([
                    'title' => $service ? $service->name : trim($data['title']),
                    'held_on' => $data['held_on'],
                ]);
            }

            if ($keepOpen) {
                self::keepOpen($gathering, $user, $clock, $data);
            }

            $gathering->updated_by = $user->id;
            $gathering->updated_at = now();
            $gathering->save();

            // Marks and visitors from after the list closed don't count. Ones queued by the app
            // before services had set times say nothing about when, and aren't checked.
            $marks = $data['marks'] ?? [];
            if ($timed) {
                $marks = array_values(array_filter($marks, function (array $mark) use ($gathering, $clock, &$late) {
                    if (blank($mark['at'] ?? null) || $gathering->isOpenAt($clock->happened($mark['at']))) {
                        return true;
                    }
                    $late++;

                    return false;
                }));
                if (filled($data['visitors_at'] ?? null) && ! $gathering->isOpenAt($clock->happened($data['visitors_at']))) {
                    unset($data['visitors_mine'], $data['visitor_count']);
                }
            }

            self::saveVisitors($gathering, $user, $data);
            self::saveMarks($gathering, $user, $marks, $clock);

            return $gathering;
        });

        $visible = $user->visibleMemberSet();

        return response()->json(
            [
                'gathering' => Gathering::syncArrays(collect([$gathering->fresh()]), $visible)->first(),
                // How many marks came after it closed, so the phone can say they weren't saved.
                ...($late ? ['late' => $late] : []),
            ],
            $created ? 201 : 200,
        );
    }

    /** Administrators, and people allowed to keep lists open for the services they mark. */
    private static function canKeepOpen(User $user, ?Service $service): bool
    {
        if (! $service) {
            return false;
        }

        return $user->isAdmin() || ($user->hasPermission('keep_open') && $service->canBeMarkedBy($user));
    }

    /**
     * Keep the list open until the time chosen, by at most a day from now. The latest choice
     * wins, so a choice that was made earlier but uploads later can't undo a newer one.
     */
    private static function keepOpen(Gathering $gathering, User $user, PhoneClock $clock, array $data): void
    {
        $until = $clock->shift($data['keep_open_until']) ?? Carbon::parse($data['keep_open_until']);
        $chosenAt = $clock->happened($data['keep_open_at'] ?? null);
        if ($gathering->opened_at && $chosenAt->lt($gathering->opened_at)) {
            return;
        }
        $gathering->open_until = $until->min(now()->addDay());
        $gathering->opened_by = $user->id;
        $gathering->opened_at = $chosenAt;
    }

    private static function notOpenMessage(Service $service): string
    {
        $before = (int) config('nachal.marking_opens_before');
        $when = $before === 60 ? 'an hour' : "{$before} minutes";

        return "{$service->name} wasn't open for marking then: it opens {$when} before it starts and closes when it ends. An administrator can keep it open longer.";
    }

    public function destroy(string $id): Response
    {
        Gate::authorize('manage');

        $gathering = Gathering::find($id);
        if ($gathering) {
            DB::transaction(function () use ($gathering) {
                DB::table('gathering_member')->where('gathering_id', $gathering->id)->delete();
                DB::table('gathering_visitors')->where('gathering_id', $gathering->id)->delete();
                $gathering->visitor_count = 0;
                $gathering->save();
                $gathering->delete();
            });
        }

        return response()->noContent();
    }

    private static function authorizeMarking(User $user, ?Service $service, ?int $ministryId): void
    {
        if ($user->isAdmin()) {
            return;
        }
        if ($service) {
            if (! $service->canBeMarkedBy($user)) {
                abort(403, "You haven't been assigned to mark {$service->name}. Ask an administrator.");
            }

            return;
        }
        if ($ministryId) {
            if (! $user->isLeader() || ! in_array($ministryId, $user->ledMinistryIds(), true)) {
                abort(403, 'Only administrators and the ministry\'s leaders mark its meetings.');
            }
            if (! $user->hasPermission('take_attendance')) {
                abort(403, "You haven't been allowed to take attendance. Ask an administrator.");
            }

            return;
        }
        abort(403, 'Only administrators mark this list. Workers mark the services and churches they are assigned to.');
    }

    /** This phone's count, and the list's total: every phone's count added up. */
    private static function saveVisitors(Gathering $gathering, User $user, array $data): void
    {
        $deviceId = $data['device_id'] ?? null;
        if (isset($data['visitors_mine']) && filled($deviceId)) {
            $count = (int) $data['visitors_mine'];
        } elseif (isset($data['visitor_count'])) {
            // An older phone sends the whole count: its own part is whatever makes the total match.
            $deviceId = "user-{$user->id}";
            $others = (int) DB::table('gathering_visitors')
                ->where('gathering_id', $gathering->id)
                ->where('device_id', '!=', $deviceId)
                ->sum('count');
            $count = (int) $data['visitor_count'] - $others;
        } else {
            return;
        }

        $now = now();
        DB::table('gathering_visitors')->upsert(
            [[
                'gathering_id' => $gathering->id,
                'device_id' => $deviceId,
                'user_id' => $user->id,
                'count' => $count,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['gathering_id', 'device_id'],
            ['user_id', 'count', 'updated_at'],
        );
        $gathering->visitor_count = Gathering::recountVisitors($gathering->id);
        $gathering->save();
    }

    /** The marks, each remembering who made it and when it was made (by the phone's clock, put right). */
    private static function saveMarks(Gathering $gathering, User $user, array $marks, PhoneClock $clock): void
    {
        // A leader marks only their own members; anyone else's marks stay as they were.
        $marks = collect($marks)->keyBy('member_id')->filter(fn ($mark, $memberId) => $user->canSeeMember($memberId));
        $present = $marks->filter(fn ($mark) => $mark['present'])->keys();
        $removeAny = $marks->filter(fn ($mark) => ! $mark['present'] && ! empty($mark['theirs']))->keys();
        $removeOwn = $marks->filter(fn ($mark) => ! $mark['present'] && empty($mark['theirs']))->keys();

        if ($removeAny->isNotEmpty()) {
            DB::table('gathering_member')->where('gathering_id', $gathering->id)->whereIn('member_id', $removeAny)->delete();
        }
        if ($removeOwn->isNotEmpty()) {
            // Their own marks, and marks from before the app said who made them.
            DB::table('gathering_member')
                ->where('gathering_id', $gathering->id)
                ->whereIn('member_id', $removeOwn)
                ->where(fn ($q) => $q->where('marked_by', $user->id)->orWhereNull('marked_by'))
                ->delete();
        }
        if ($present->isNotEmpty()) {
            // Ignore anyone deleted from the directory while the phone was offline.
            // Someone already marked keeps the first usher's mark.
            $known = Member::whereIn('id', $present)->pluck('id');
            DB::table('gathering_member')->insertOrIgnore(
                $known->map(fn ($memberId) => [
                    'gathering_id' => $gathering->id,
                    'member_id' => $memberId,
                    'marked_by' => $user->id,
                    'marked_at' => $clock->happened($marks[$memberId]['at'] ?? null),
                ])->all(),
            );
        }
    }
}
