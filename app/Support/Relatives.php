<?php

namespace App\Support;

use App\Models\Member;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Family links between members. Every link is stored in both directions, so
 * saving "Kwame is Ama's spouse" also records "Ama is Kwame's spouse".
 */
class Relatives
{
    public static function kinds(): array
    {
        return array_keys(config('nachal.relatives'));
    }

    public static function inverse(string $kind): string
    {
        return config("nachal.relatives.{$kind}.inverse", $kind);
    }

    /**
     * Make a member's family links match the list given, updating the other side of each link.
     *
     * @param  array<int, array{member_id: string, kind: string}>  $links
     */
    public static function sync(string $memberId, array $links): void
    {
        $wanted = collect($links)
            ->filter(fn ($link) => $link['member_id'] !== $memberId)
            ->mapWithKeys(fn ($link) => [$link['member_id'] => $link['kind']]);

        // Ignore anyone deleted while the phone was offline.
        $wanted = $wanted->only(Member::whereIn('id', $wanted->keys())->pluck('id')->all());

        $current = DB::table('member_relatives')->where('member_id', $memberId)->pluck('kind', 'relative_id');

        $removed = $current->keys()->diff($wanted->keys())->values();
        $changed = $wanted->filter(fn ($kind, $relativeId) => $current->get($relativeId) !== $kind);

        if ($removed->isNotEmpty()) {
            DB::table('member_relatives')->where('member_id', $memberId)->whereIn('relative_id', $removed)->delete();
            DB::table('member_relatives')->whereIn('member_id', $removed)->where('relative_id', $memberId)->delete();
        }

        foreach ($changed as $relativeId => $kind) {
            DB::table('member_relatives')->upsert([
                ['member_id' => $memberId, 'relative_id' => $relativeId, 'kind' => $kind],
                ['member_id' => $relativeId, 'relative_id' => $memberId, 'kind' => self::inverse($kind)],
            ], ['member_id', 'relative_id'], ['kind']);
        }

        // The relatives' own records changed too: bump them so other phones download them.
        self::touch($removed->merge($changed->keys()));
    }

    /** Remove every link to and from a member (used when they're deleted). */
    public static function detachAll(string $memberId): void
    {
        $relativeIds = DB::table('member_relatives')->where('member_id', $memberId)->pluck('relative_id');

        DB::table('member_relatives')
            ->where('member_id', $memberId)
            ->orWhere('relative_id', $memberId)
            ->delete();

        self::touch($relativeIds);
    }

    /**
     * Links for many members at once, keyed by member id.
     *
     * @return Collection<string, array<int, array{member_id: string, kind: string}>>
     */
    public static function forMembers(Collection $memberIds): Collection
    {
        return DB::table('member_relatives')
            ->whereIn('member_id', $memberIds)
            ->get()
            ->groupBy('member_id')
            ->map(fn ($rows) => $rows->map(fn ($row) => [
                'member_id' => $row->relative_id,
                'kind' => $row->kind,
            ])->values()->all());
    }

    private static function touch(Collection $ids): void
    {
        if ($ids->isNotEmpty()) {
            Member::whereIn('id', $ids->unique()->values())->update(['updated_at' => now()]);
        }
    }
}
