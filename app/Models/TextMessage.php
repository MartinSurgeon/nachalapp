<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One send: the same text to a group of people. */
class TextMessage extends Model
{
    use HasUuids;

    protected $fillable = ['kind', 'body', 'audience', 'unicode'];

    protected function casts(): array
    {
        return [
            'unicode' => 'boolean',
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'credits' => 'integer',
        ];
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(TextRecipient::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function toApiArray(bool $withRecipients = false): array
    {
        $data = [
            'id' => $this->id,
            'kind' => $this->kind,
            'body' => $this->body,
            'audience' => $this->audience,
            'unicode' => $this->unicode,
            'recipient_count' => $this->recipient_count,
            'sent_count' => $this->sent_count,
            'failed_count' => $this->failed_count,
            'credits' => $this->credits,
            'status' => $this->status,
            'error' => $this->error,
            'sent_by' => $this->sender?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($withRecipients) {
            $data['recipients'] = $this->recipients
                ->sortBy([['status', 'asc'], ['name', 'asc']])
                ->map(fn (TextRecipient $r) => [
                    'member_id' => $r->member_id,
                    'name' => $r->name,
                    'phone' => '+'.$r->phone,
                    'parts' => $r->parts,
                    'status' => $r->status,
                    'reason' => $r->reason,
                ])
                ->values();
        }

        return $data;
    }
}
