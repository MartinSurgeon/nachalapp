<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A service or church inside Nachal whose attendance is taken: First service, Saved Church,
 * K church (a part of Saved Church). Its people are those put in it one by one, plus everyone
 * in the ministries put in it; an open one lists the whole church. Only its ushers (and
 * administrators) mark it. A church with parts has no list of its own: each part has one.
 */
class Service extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'parent_id', 'open'];

    protected function casts(): array
    {
        return ['open' => 'boolean'];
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
            'ministry_ids' => $this->ministries->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'ushers' => $this->ushers->sortBy('name')->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
