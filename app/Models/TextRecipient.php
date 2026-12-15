<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person a text went to (or failed to reach). */
class TextRecipient extends Model
{
    protected $fillable = ['member_id', 'name', 'phone', 'parts', 'status', 'code', 'reason', 'provider_id'];

    protected function casts(): array
    {
        return ['parts' => 'integer', 'code' => 'integer'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(TextMessage::class, 'text_message_id');
    }
}
