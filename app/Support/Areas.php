<?php

namespace App\Support;

use App\Models\Area;
use Illuminate\Support\Facades\DB;

/**
 * Areas where members live (Adenta, Kasoa…). Two names that differ only in capitals or spaces
 * are the same area, so the list never holds "Adenta" and "adenta" side by side.
 */
final class Areas
{
    /** How names are compared: "East  legon " and "East Legon" are the same. */
    public static function key(string $name): string
    {
        return mb_strtolower(self::tidy($name));
    }

    /** The name as it's kept: spaces at the ends and doubled spaces taken out. */
    public static function tidy(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** The area with this name, ignoring capitals and spaces. */
    public static function findByName(string $name): ?Area
    {
        $key = self::key($name);

        // Areas are few (tens, not thousands), and SQLite and MySQL compare case differently.
        return $key === '' ? null : Area::query()->get(['id', 'name'])->first(fn (Area $a) => self::key($a->name) === $key);
    }

    public static function findOrCreate(string $name): ?Area
    {
        $name = self::tidy($name);
        if ($name === '') {
            return null;
        }

        return self::findByName($name) ?? Area::create(['name' => mb_substr($name, 0, 80)]);
    }

    /**
     * The area a phone means. A phone that was offline may still use an area that has since been
     * merged into another: follow the merge. An area that was deleted means no area.
     */
    public static function resolve(mixed $id): ?Area
    {
        if (! is_numeric($id)) {
            return null;
        }

        $area = Area::withTrashed()->find((int) $id);
        for ($hops = 0; $area?->trashed() && $area->merged_into_id && $hops < 10; $hops++) {
            $area = Area::withTrashed()->find($area->merged_into_id);
        }

        return $area && ! $area->trashed() ? $area : null;
    }

    /**
     * The best of several spellings of one place: one that starts with a capital letter, then the most used.
     * With none capitalised, each word gets a capital: "east legon" becomes "East Legon".
     *
     * @param  array<string, int>  $counts  spelling => how many people have it
     */
    public static function bestSpelling(array $counts): string
    {
        $spellings = array_keys($counts);
        usort($spellings, function (string $a, string $b) use ($counts) {
            $capital = fn (string $s) => preg_match('/^\p{Lu}/u', $s) ? 0 : 1;

            return [$capital($a), -$counts[$a], $a] <=> [$capital($b), -$counts[$b], $b];
        });
        $best = $spellings[0];

        return preg_match('/^\p{Lu}/u', $best) ? $best : mb_convert_case($best, MB_CASE_TITLE);
    }

    /** Turns the places typed before areas existed into the first list of areas. Run once, by a migration. */
    public static function fromTypedLocations(): void
    {
        $groups = [];
        $rows = DB::table('members')->whereNull('area_id')->whereNotNull('location')->get(['id', 'location']);
        foreach ($rows as $row) {
            $name = mb_substr(self::tidy((string) $row->location), 0, 80);
            if ($name === '') {
                continue;
            }
            $key = self::key($name);
            $groups[$key]['spellings'][$name] = ($groups[$key]['spellings'][$name] ?? 0) + 1;
            $groups[$key]['ids'][] = $row->id;
        }

        $now = now();
        foreach ($groups as $group) {
            $name = self::bestSpelling($group['spellings']);
            $areaId = DB::table('areas')->insertGetId(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            foreach (array_chunk($group['ids'], 500) as $ids) {
                DB::table('members')->whereIn('id', $ids)->update(['area_id' => $areaId, 'location' => $name]);
            }
        }
    }
}
