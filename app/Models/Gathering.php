<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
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
        'visitor_count',
    ];

    protected function casts(): array
    {
        return [
            'held_on' => 'date:Y-m-d',
            'visitor_count' => 'integer',
        ];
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
     * The shape phones store locally.
     *
     * @param  list<string>|null  $presentIds  Pass when loading in bulk, to skip a query per gathering.
     */
    public function toSyncArray(?array $presentIds = null): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'held_on' => $this->held_on?->format('Y-m-d'),
            'ministry_id' => $this->ministry_id,
            'visitor_count' => $this->visitor_count,
            'present_ids' => $presentIds ?? self::presentIds(collect([$this->id]))->get($this->id, []),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
