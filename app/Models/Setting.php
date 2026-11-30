<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array', 'is_secret' => 'boolean'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::rememberForever('settings:all', fn () => static::query()->pluck('value', 'key')->all());
        return array_key_exists($key, $all) ? ($all[$key]['v'] ?? $default) : $default;
    }

    public static function put(string $key, mixed $value, bool $secret = false): void
    {
        static::updateOrCreate(['key' => $key], ['value' => ['v' => $value], 'is_secret' => $secret]);
        Cache::forget('settings:all');
    }
}
