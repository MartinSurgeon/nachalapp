<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ministry extends Model
{
    use SoftDeletes;

    protected $fillable = ['name'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class);
    }

    /** The people who lead it. They sign in as ministry leaders and see only their members. */
    public function leaders(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ministry_leaders')->withTimestamps();
    }

    /** The shape phones store locally. */
    public function toSyncArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'leader_names' => $this->leaders->sortBy('name')->pluck('name')->values()->all(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
