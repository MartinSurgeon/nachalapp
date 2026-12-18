<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One service or meeting on one day, and who came. */
class Gathering extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'title',
        'held_on',
        'ministry_id',
        'service_id',
        'visitor_count',
    ];

    protected function casts(): array
    {
        return [
            'held_on' => 'date:Y-m-d',
            'visitor_count' => 'integer',
            'open_until' => 'datetime',
            'opened_at' => 'datetime',
        ];
    }

    /** The service or church this is a list of, when it is one (deleted ones included). */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    /**
     * Whether a mark made at this moment counts. A service with set times can be marked from an
     * hour before it starts until it ends, or while someone allowed keeps the list open. Ministry
     * meetings, one-off events and services with no set time can be marked at any time.
     * Administrators aren't held to this (the controller checks).
     */
    public function isOpenAt(Carbon $at): bool
    {
        if ($this->open_until && $at->lte($this->open_until)) {
            return true;
        }

        return $this->service ? $this->service->isOnAt($this->held_on->format('Y-m-d'), $at) : true;
    }

    /**
     * Who came to each gathering, keyed by gathering id.
     *
     * @return Collection<string, list<string>>
     */
    public static function presentIds(Collection $gatheringIds): Collection
    {
        return DB::table('gathering_member')
            ->whereIn('gathering_id', $gatheringIds)
            ->get()
            ->groupBy('gathering_id')
            ->map(fn ($rows) => $rows->pluck('member_id')->values()->all());
    }

    /**
     * Gatherings in the shape phones store, loading the marks, the visitor counts and the
     * ushers' names in a few queries. With $visible (a leader's member set), only marks of
     * people they may see go out.
     *
     * @param  Collection<int, Gathering>  $gatherings
     * @param  array<string, true>|null  $visible
     * @return Collection<int, array>
     */
    public static function syncArrays(Collection $gatherings, ?array $visible = null): Collection
    {
        $ids = $gatherings->pluck('id');
        $marks = $ids->isEmpty() ? collect() : DB::table('gathering_member')->whereIn('gathering_id', $ids)->get();
        if ($visible !== null) {
            $marks = $marks->filter(fn ($row) => isset($visible[$row->member_id]));
        }
        // The names of the ushers, and of whoever kept a list open.
        $markerIds = $marks->pluck('marked_by')->merge($gatherings->pluck('opened_by'))->filter()->unique()->values();
        $names = $markerIds->isEmpty() ? collect() : User::whereIn('id', $markerIds)->pluck('name', 'id');
        $marks = $marks->groupBy('gathering_id');
        $visitors = $ids->isEmpty() ? collect() : DB::table('gathering_visitors')->whereIn('gathering_id', $ids)->get()->groupBy('gathering_id');

        return $gatherings->map(fn (Gathering $g) => $g->toSyncArray(
            $marks->get($g->id, collect()),
            $visitors->get($g->id, collect()),
            $names,
        ))->values();
    }

    /** The list's visitors: each phone's own count, added up (never below none). */
    public static function recountVisitors(string $id): int
    {
        return max(0, (int) DB::table('gathering_visitors')->where('gathering_id', $id)->sum('count'));
    }

    /**
     * The shape phones store locally. present_ids is who came; marked says who marked each one
     * and when ([user id, time]), with the ushers' names in markers; visitor_counts is each
     * phone's own count, so a phone knows its part of the total. kept_open says until when
     * someone kept it open after its service's end time, who and when they chose it.
     */
    public function toSyncArray(?Collection $marks = null, ?Collection $visitors = null, ?Collection $names = null): array
    {
        $marks ??= DB::table('gathering_member')->where('gathering_id', $this->id)->get();
        $visitors ??= DB::table('gathering_visitors')->where('gathering_id', $this->id)->get();
        $names ??= User::whereIn('id', $marks->pluck('marked_by')->push($this->opened_by)->filter()->unique()->values())->pluck('name', 'id');

        $marked = [];
        $markers = [];
        foreach ($marks as $row) {
            $marked[$row->member_id] = [
                $row->marked_by ? (int) $row->marked_by : null,
                $row->marked_at ? Carbon::parse($row->marked_at)->toIso8601String() : null,
            ];
            if ($row->marked_by && isset($names[$row->marked_by])) {
                $markers[(int) $row->marked_by] = $names[$row->marked_by];
            }
        }

        return [
            'id' => $this->id,
            'title' => $this->title,
            'held_on' => $this->held_on?->format('Y-m-d'),
            'ministry_id' => $this->ministry_id,
            'service_id' => $this->service_id,
            'kept_open' => $this->open_until ? [
                'until' => $this->open_until->toIso8601String(),
                'by' => $this->opened_by ? (int) $this->opened_by : null,
                'name' => $this->opened_by ? ($names[$this->opened_by] ?? null) : null,
                'at' => $this->opened_at?->toIso8601String(),
            ] : null,
            'visitor_count' => $this->visitor_count,
            'visitor_counts' => (object) $visitors->mapWithKeys(fn ($row) => [$row->device_id => (int) $row->count])->all(),
            'present_ids' => $marks->pluck('member_id')->values()->all(),
            'marked' => (object) $marked,
            'markers' => (object) $markers,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
