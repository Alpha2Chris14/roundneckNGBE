<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class OrderEvent extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = [];

    protected function casts(): array
    {
        return ["meta" => "array", "visible_to_customer" => "boolean"];
    }
}
