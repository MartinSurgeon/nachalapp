<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A church-wide setting changed in the app, stored as JSON under a key. */
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function read(string $key, array $default = []): array
    {
        return array_replace($default, static::find($key)?->value ?? []);
    }

    public static function write(string $key, array $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** Birthday texts: off until an administrator switches them on. */
    public static function birthdayTexts(): array
    {
        return static::read('birthday_texts', ['enabled' => false, 'text' => config('nachal.sms.birthday_text')]);
    }
}
