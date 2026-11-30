<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Location extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["address" => "array", "is_default" => "boolean", "is_active" => "boolean"];
    }

    public static function default(): self
    {
        return static::where("is_default", true)->first()
            ?? static::create(["name" => "Main warehouse", "code" => "main", "is_default" => true]);
    }
}
