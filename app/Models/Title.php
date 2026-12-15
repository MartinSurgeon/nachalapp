<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A title such as Bishop (Bp.) or Reverend (Rev.), written before a member's name. */
class Title extends Model
{
    use SoftDeletes;

    /** How many colours the app has for titles (resources/js/title-store.js lists them). */
    public const COLOURS = 5;

    protected $fillable = ['name', 'short_name'];

    protected static function booted(): void
    {
        // A new title takes the colour the current titles use least, so they stay easy to tell apart.
        static::creating(function (Title $title) {
            $used = self::query()->pluck('colour')->countBy();
            $title->colour = collect(range(0, self::COLOURS - 1))
                ->sortBy(fn (int $colour) => [$used->get($colour, 0), $colour])
                ->first();
        });
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /** What goes before the name: the short form, or the whole title when it has none. */
    public function prefix(): string
    {
        return $this->short_name ?: $this->name;
    }

    /** The shape phones store locally. */
    public function toSyncArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'short_name' => $this->short_name,
            'colour' => (int) $this->colour,
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
