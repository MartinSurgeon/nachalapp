<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Gathering;
use App\Models\Member;
use App\Models\MemberNote;
use App\Models\Ministry;
use App\Models\Title;
use App\Support\Backups;
use App\Support\Relatives;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phones call this to download what changed since their last sync.
 * Without "since" it returns the whole directory; with it, only rows updated
 * at or after that time, including deleted ones so phones can remove them.
 *
 * A ministry leader gets only the members of the ministries they lead, and only those
 * ministries. Phones send back the "scope" from their last sync: when it no longer matches
 * (someone joined or left their ministry, or they lead a different one), they get everything
 * again, so anyone they may no longer see is dropped from the phone.
 */
class SyncController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date'], 'scope' => ['nullable', 'string', 'max:40']]);
        $user = $request->user();

        // Taken before querying, so anything saved during this request is picked up next time.
        $serverTime = now();
        $scope = $user->scopeKey();
        $sameScope = $request->filled('scope') ? $request->query('scope') === $scope : $user->seesEveryone();
        $since = $request->filled('since') && $sameScope ? Carbon::parse($request->query('since')) : null;

        $visible = $user->visibleMemberSet();
        $visibleIds = $visible === null ? null : array_keys($visible);
        $led = $user->seesEveryone() ? null : $user->ledMinistryIds();

        $members = Member::query()
            ->with(['archivedBy:id,name', 'createdBy:id,name', 'updatedBy:id,name'])
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('id', $visibleIds))
            ->orderBy('first_name')
            ->get();

        $ministryIds = DB::table('member_ministry')
            ->whereIn('member_id', $members->pluck('id'))
            ->when($led !== null, fn ($q) => $q->whereIn('ministry_id', $led))
            ->get()
            ->groupBy('member_id')
            ->map(fn ($rows) => $rows->pluck('ministry_id')->map(fn ($id) => (int) $id)->values()->all());

        $relatives = Relatives::forMembers($members->pluck('id'));
        if ($visible !== null) {
            // Family links to people outside their ministries stay off a leader's phone.
            $relatives = $relatives->map(fn (array $links) => array_values(array_filter($links, fn (array $l) => isset($visible[$l['member_id']]))));
        }

        $ministries = Ministry::query()
            ->with('leaders:id,name')
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->when($led !== null, fn ($q) => $q->whereIn('id', $led))
            ->orderBy('name')
            ->get();

        $titles = Title::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->get();

        // Every area, for everyone: only names, which say nothing about who lives where.
        $areas = Area::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->orderBy('name')
            ->get();

        // Attendance from the last year or so; older lists stay on the server.
        $gatherings = Gathering::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->where('held_on', '>=', now()->subDays(config('nachal.attendance_days_on_phone'))->toDateString())
            // A leader gets services and their own ministries' meetings, not other ministries'.
            ->when($led !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('ministry_id')->orWhereIn('ministry_id', $led)))
            ->orderBy('held_on')
            ->get();
        $presentIds = Gathering::presentIds($gatherings->pluck('id'));
        if ($visible !== null) {
            $presentIds = $presentIds->map(fn (array $ids) => array_values(array_filter($ids, fn ($id) => isset($visible[$id]))));
        }

        // Follow-up notes. A note this person may not read (confidential, or someone they can no
        // longer see) goes out only as "remove it", so it disappears from phones that had it.
        $notes = MemberNote::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('member_id', $visibleIds))
            ->whereHas('member')
            ->orderBy('created_at')
            ->get()
            ->map(fn (MemberNote $n) => $n->isVisibleTo($user) ? $n->toSyncArray() : ($since ? $n->toTombstone() : null))
            ->filter()
            ->values();

        return response()->json([
            'server_time' => $serverTime->toIso8601String(),
            // So phones notice when an administrator changes what this person may do.
            'user' => AuthController::userPayload($user),
            // When the last nightly backup was made, for the administrators' Account and Home pages.
            'backup' => $user->isAdmin() ? Backups::status() : null,
            'full' => $since === null,
            'scope' => $scope,
            'members' => $members->map(fn (Member $m) => $m->toSyncArray($ministryIds->get($m->id, []), $relatives->get($m->id, [])))->values(),
            'notes' => $notes,
            'ministries' => $ministries->map(fn (Ministry $m) => $m->toSyncArray())->values(),
            'titles' => $titles->map(fn (Title $t) => $t->toSyncArray())->values(),
            'areas' => $areas->map(fn (Area $a) => $a->toSyncArray())->values(),
            'gatherings' => $gatherings->map(fn (Gathering $g) => $g->toSyncArray($presentIds->get($g->id, [])))->values(),
            'options' => [
                'genders' => config('nachal.genders'),
                'relatives' => config('nachal.relatives'),
                'roles' => config('nachal.roles'),
                'phone_country_code' => (string) config('nachal.phone_country_code'),
                'gathering_titles' => config('nachal.gathering_titles'),
                'missing_after_weeks' => config('nachal.missing_after_weeks'),
                'missed_text' => config('nachal.missed_text'),
                'archive_reasons' => config('nachal.archive_reasons'),
                'note_reasons' => config('nachal.note_reasons'),
            ],
        ]);
    }
}
