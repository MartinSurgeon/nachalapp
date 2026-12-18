<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Gathering;
use App\Models\Member;
use App\Models\MemberNote;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\Setting;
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

        // The services and churches each person was put in one by one.
        $serviceIds = DB::table('member_service')
            ->join('services', 'services.id', '=', 'member_service.service_id')
            ->whereNull('services.deleted_at')
            ->whereIn('member_service.member_id', $members->pluck('id'))
            ->orderBy('member_service.service_id')
            ->get(['member_service.member_id', 'member_service.service_id'])
            ->groupBy('member_id')
            ->map(fn ($rows) => $rows->pluck('service_id')->map(fn ($id) => (int) $id)->values()->all());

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

        // Services and churches, for everyone: their names, ministries and ushers, not who is in them.
        $services = Service::query()
            ->with(['ministries:id', 'ushers:id,name'])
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
            'members' => $members->map(fn (Member $m) => $m->toSyncArray($ministryIds->get($m->id, []), $relatives->get($m->id, []), serviceIds: $serviceIds->get($m->id, [])))->values(),
            'notes' => $notes,
            'ministries' => $ministries->map(fn (Ministry $m) => $m->toSyncArray())->values(),
            'titles' => $titles->map(fn (Title $t) => $t->toSyncArray())->values(),
            'areas' => $areas->map(fn (Area $a) => $a->toSyncArray())->values(),
            'services' => $services->map(fn (Service $s) => $s->toSyncArray())->values(),
            'gatherings' => Gathering::syncArrays($gatherings, $visible),
            'options' => [
                'genders' => config('nachal.genders'),
                'relatives' => config('nachal.relatives'),
                'roles' => config('nachal.roles'),
                'phone_country_code' => (string) config('nachal.phone_country_code'),
                'missing_after_weeks' => config('nachal.missing_after_weeks'),
                // Minutes before a service's start time that marking opens.
                'marking_opens_before' => (int) config('nachal.marking_opens_before'),
                'missed_text' => config('nachal.missed_text'),
                'archive_reasons' => config('nachal.archive_reasons'),
                'note_reasons' => config('nachal.note_reasons'),
                // Whether the member form asks for the year of birth (an administrator's choice).
                'birth_year' => Setting::asksBirthYear(),
            ],
        ]);
    }
}
