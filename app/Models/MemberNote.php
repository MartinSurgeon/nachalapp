<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * What happened when someone followed a member up: "Called Ama: she's been sick, will come Sunday".
 * Everyone who can see the member sees the note, unless it's confidential: then only administrators
 * and the person who wrote it. The app also writes one when someone is archived or brought back.
 */
class MemberNote extends Model
{
    use HasUuids, SoftDeletes;

    public const KINDS = ['note', 'archived', 'restored'];

    protected $fillable = ['reason', 'body', 'confidential', 'contacted_on'];

    protected function casts(): array
    {
        return [
            'confidential' => 'boolean',
            'contacted_on' => 'date:Y-m-d',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Whether this person may read the note (they must also be able to see the member). */
    public function isVisibleTo(User $user): bool
    {
        if ($this->trashed() || ! $user->canSeeMember($this->member_id)) {
            return false;
        }

        return ! $this->confidential || $user->isAdmin() || (int) $this->user_id === (int) $user->id;
    }

    /** One of the app's own entries, made when someone is archived or brought back. */
    public static function record(Member $member, User $by, string $kind, ?string $reason = null, ?string $body = null): self
    {
        $note = new self(['reason' => $reason, 'body' => $body, 'contacted_on' => now()->toDateString()]);
        $note->id = (string) Str::uuid();
        $note->member_id = $member->id;
        $note->user_id = $by->id;
        $note->author_name = $by->name;
        $note->kind = $kind;
        $note->save();

        return $note;
    }

    /** The shape phones store locally. */
    public function toSyncArray(): array
    {
        return [
            'id' => $this->id,
            'member_id' => $this->member_id,
            'kind' => $this->kind,
            'reason' => $this->reason,
            'body' => $this->body,
            'confidential' => (bool) $this->confidential,
            'contacted_on' => $this->contacted_on?->format('Y-m-d'),
            'author_id' => $this->user_id,
            'author_name' => $this->author_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }

    /** What a phone that may not (or no longer) read the note gets: just "remove it". */
    public function toTombstone(): array
    {
        return ['id' => $this->id, 'deleted_at' => ($this->deleted_at ?? now())->toIso8601String()];
    }
}
