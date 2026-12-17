<?php

namespace App\Models;

use App\Support\Relatives;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'first_name',
        'last_name',
        'gender',
        'date_of_birth',
        'phone',
        'email',
    ];

    protected static function booted(): void
    {
        // Wherever a full date of birth is written, its day and month go in birthday too.
        static::saving(function (Member $member) {
            if ($member->date_of_birth && $member->isDirty('date_of_birth')) {
                $member->birthday = $member->date_of_birth->format('m-d');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'archived_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * Their date of birth as phones read it: "1988-12-25", or "--12-25" when only the day and
     * month are known (the way ISO 8601 writes a date without a year). Null when not added.
     */
    public function birthDate(): ?string
    {
        if ($this->date_of_birth) {
            return $this->date_of_birth->format('Y-m-d');
        }

        return $this->birthday ? '--'.$this->birthday : null;
    }

    /** Set from "1988-12-25", "--12-25" or nothing. The day and month go in birthday either way. */
    public function setBirthDate(?string $value): void
    {
        if (blank($value)) {
            $this->date_of_birth = null;
            $this->birthday = null;
        } elseif (str_starts_with($value, '--')) {
            $this->date_of_birth = null;
            $this->birthday = substr($value, 2, 5);
        } else {
            $this->date_of_birth = $value;
            $this->birthday = substr($value, 5, 5);
        }
    }

    /** Taken off the lists (stopped coming, moved away, passed away…), but kept. */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Only people still on the lists: not archived. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    /** Where they live, from the church's list of areas. */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** Who added them to the directory. */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Who last changed their details. */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(MemberNote::class);
    }

    public function title(): BelongsTo
    {
        return $this->belongsTo(Title::class);
    }

    /** How a text greets them: "Rev. Kwame", or just "Kwame" without a title. */
    public function greetingName(): string
    {
        $first = trim((string) $this->first_name) ?: 'friend';
        $title = $this->title_id ? $this->title : null;

        return $title ? $title->prefix().' '.$first : $first;
    }

    public function ministries(): BelongsToMany
    {
        return $this->belongsToMany(Ministry::class);
    }

    /** The services and churches they were put in one by one (not through a ministry). */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    public function photoUrl(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        // The version changes only when the photo does, so phones can cache it forever.
        return '/api/members/'.$this->id.'/photo?v='.$this->photo_version;
    }

    /**
     * The shape phones store locally.
     *
     * Pass ministry ids and family links when loading in bulk, to skip queries per member.
     *
     * Pass the viewer for a ministry leader: they get only their own ministries and the relatives
     * they may see, so nothing about other people reaches their phone.
     *
     * @param  list<int>|null  $ministryIds
     * @param  list<array{member_id: string, kind: string}>|null  $relatives
     */
    public function toSyncArray(?array $ministryIds = null, ?array $relatives = null, ?User $viewer = null, ?array $serviceIds = null): array
    {
        $ministryIds ??= $this->ministries()->pluck('ministries.id')->map(fn ($id) => (int) $id)->all();
        $serviceIds ??= $this->services()->pluck('services.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $relatives ??= Relatives::forMembers(collect([$this->id]))->get($this->id, []);

        if ($viewer && ! $viewer->seesEveryone()) {
            $led = $viewer->ledMinistryIds();
            $ministryIds = array_values(array_intersect($ministryIds, $led));
            $relatives = array_values(array_filter($relatives, fn (array $link) => $viewer->canSeeMember($link['member_id'])));
        }

        return [
            'id' => $this->id,
            'title_id' => $this->title_id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'gender' => $this->gender,
            'date_of_birth' => $this->birthDate(),
            'area_id' => $this->area_id,
            'directions' => $this->directions,
            'digital_address' => $this->digital_address,
            // The area's name, for phones still on an older version of the app.
            'location' => $this->location,
            'phone' => $this->phone,
            'email' => $this->email,
            'ministry_ids' => $ministryIds,
            'service_ids' => $serviceIds,
            'relatives' => $relatives,
            'photo_url' => $this->photoUrl(),
            'archived_at' => $this->archived_at?->toIso8601String(),
            'archive_reason' => $this->archive_reason,
            'archive_note' => $this->archive_note,
            'archived_by_name' => $this->archived_at ? $this->archivedBy?->name : null,
            // Who did what. A name is missing when that worker has since been removed.
            'added_by_name' => $this->createdBy?->name,
            'changed_by_name' => $this->edited_at ? $this->updatedBy?->name : null,
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
