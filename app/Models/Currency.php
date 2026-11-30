<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Currency extends Model
{
    protected $primaryKey = "code";
    public $incrementing = false;
    protected $keyType = "string";
    protected $guarded = [];

    protected function casts(): array
    {
        return ["is_enabled" => "boolean", "rate_updated_at" => "datetime"];
    }
}
