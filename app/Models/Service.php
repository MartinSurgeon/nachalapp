<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A service or church inside Nachal whose attendance is taken: First service, Saved Church,
 * K church (a part of Saved Church). Its people are those put in it one by one, plus everyone
 * in the ministries put in it; an open one lists the whole church. Only its ushers (and
 * administrators) mark it. A church with parts has no list of its own: each part has one.
 *
 * It can have days and times, like Sundays from 7:00 to 9:30am. Then its list can be marked
 * from an hour before it starts until it ends, unless someone allowed keeps it open longer
 * (Gathering::isOpenAt). A part with no times of its own uses its church's. One with no set
 * time can be marked at any time. The same rules run on phones (service-times.js).
 */
class Service extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'parent_id', 'open', 'days', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['open' => 'boolean'];
    }

    /** The days it is held, 0 for Sunday to 6 for Saturday. None means any day. */
    public function dayList(): array
    {
        return $this->days === null || $this->days === '' ? [] : array_map('intval', explode(',', $this->days));
    }

    /** "07:00:00" as "07:00". */
    private static function hhmm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    /**
     * When it is held: its own days and times, or its church's when it has none of its own.
     * Null when neither has a set time.
     *
     * @return array{days: list<int>, starts: string, ends: string}|null
     */
    public function schedule(): ?array
    {
        $source = $this->starts_at && $this->ends_at ? $this : $this->parent;
        if (! $source || ! $source->starts_at || ! $source->ends_at) {
            return null;
        }

        return ['days' => $source->dayList(), 'starts' => self::hhmm($source->starts_at), 'ends' => self::hhmm($source->ends_at)];
    }

    /**
     * When the list for this date can be marked, without being kept open: from an hour before
     * it starts until it ends (the next morning, for one that ends after midnight). Null when it
     * isn't held on that day.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public static function windowOn(array $schedule, string $date): ?array
    {
        $day = Carbon::parse($date)->startOfDay();
        if ($schedule['days'] && ! in_array($day->dayOfWeek, $schedule['days'], true)) {
            return null;
        }
        $starts = $day->copy()->setTimeFromTimeString($schedule['starts']);
        $ends = $day->copy()->setTimeFromTimeString($schedule['ends']);
        if ($ends->lte($starts)) {
            $ends->addDay();
        }

        return [$starts->copy()->subMinutes((int) config('nachal.marking_opens_before')), $ends];
    }

    /** Whether its list for this date can be marked at this moment, without being kept open. */
    public function isOnAt(string $date, Carbon $at): bool
    {
        $schedule = $this->schedule();
        if (! $schedule) {
            return true;
        }
        $window = self::windowOn($schedule, $date);

        return $window !== null && $at->betweenIncluded($window[0], $window[1]);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'parent_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(Service::class, 'parent_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class);
    }

    public function ministries(): BelongsToMany
    {
        return $this->belongsToMany(Ministry::class);
    }

    public function ushers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'service_usher');
    }

    /** Whether this person may mark this service's attendance: its ushers, or its church's. */
    public function canBeMarkedBy(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        $ids = array_filter([$this->id, $this->parent_id]);

        return $user->usherOf()->whereIn('services.id', $ids)->exists();
    }

    /** The shape phones store locally. Who is in it travels with each member (service_ids). */
    public function toSyncArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'parent_id' => $this->parent_id,
            'open' => $this->open,
            // Its own days and times; a part without them uses its church's (worked out on the phone).
            'days' => $this->dayList(),
            'starts_at' => self::hhmm($this->starts_at),
            'ends_at' => self::hhmm($this->ends_at),
            'ministry_ids' => $this->ministries->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'ushers' => $this->ushers->sortBy('name')->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
