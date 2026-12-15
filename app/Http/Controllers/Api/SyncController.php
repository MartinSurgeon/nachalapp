<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gathering;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Title;
use App\Support\Relatives;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phones call this to download what changed since their last sync.
 * Without "since" it returns the whole directory; with it, only rows updated
 * at or after that time, including deleted ones so phones can remove them.
 */
class SyncController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date']]);

        // Taken before querying, so anything saved during this request is picked up next time.
        $serverTime = now();
        $since = $request->filled('since') ? Carbon::parse($request->query('since')) : null;

        $members = Member::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->orderBy('first_name')
            ->get();

        $ministryIds = DB::table('member_ministry')
            ->whereIn('member_id', $members->pluck('id'))
            ->get()
            ->groupBy('member_id')
            ->map(fn ($rows) => $rows->pluck('ministry_id')->map(fn ($id) => (int) $id)->values()->all());

        $relatives = Relatives::forMembers($members->pluck('id'));

        $ministries = Ministry::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->orderBy('name')
            ->get();

        $titles = Title::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->get();

        // Attendance from the last year or so; older lists stay on the server.
        $gatherings = Gathering::query()
            ->when($since, fn ($q) => $q->withTrashed()->where('updated_at', '>=', $since))
            ->where('held_on', '>=', now()->subDays(config('nachal.attendance_days_on_phone'))->toDateString())
            ->orderBy('held_on')
            ->get();
        $presentIds = Gathering::presentIds($gatherings->pluck('id'));

        return response()->json([
            'server_time' => $serverTime->toIso8601String(),
            // So phones notice when an administrator changes what this person may do.
            'user' => AuthController::userPayload($request->user()),
            'full' => $since === null,
            'members' => $members->map(fn (Member $m) => $m->toSyncArray($ministryIds->get($m->id, []), $relatives->get($m->id, [])))->values(),
            'ministries' => $ministries->map(fn (Ministry $m) => $m->toSyncArray())->values(),
            'titles' => $titles->map(fn (Title $t) => $t->toSyncArray())->values(),
            'gatherings' => $gatherings->map(fn (Gathering $g) => $g->toSyncArray($presentIds->get($g->id, [])))->values(),
            'options' => [
                'genders' => config('nachal.genders'),
                'relatives' => config('nachal.relatives'),
                'roles' => config('nachal.roles'),
                'phone_country_code' => (string) config('nachal.phone_country_code'),
                'gathering_titles' => config('nachal.gathering_titles'),
                'missing_after_weeks' => config('nachal.missing_after_weeks'),
                'missed_text' => config('nachal.missed_text'),
            ],
        ]);
    }
}
