<?php

namespace App\Models;

use App\Support\Relatives;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'first_name',
        'last_name',
        'gender',
        'date_of_birth',
        'location',
        'phone',
        'email',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
        ];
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
     * @param  list<int>|null  $ministryIds
     * @param  list<array{member_id: string, kind: string}>|null  $relatives
     */
    public function toSyncArray(?array $ministryIds = null, ?array $relatives = null): array
    {
        return [
            'id' => $this->id,
            'title_id' => $this->title_id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'gender' => $this->gender,
            'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
            'location' => $this->location,
            'phone' => $this->phone,
            'email' => $this->email,
            'ministry_ids' => $ministryIds ?? $this->ministries()->pluck('ministries.id')->map(fn ($id) => (int) $id)->all(),
            'relatives' => $relatives ?? Relatives::forMembers(collect([$this->id]))->get($this->id, []),
            'photo_url' => $this->photoUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
