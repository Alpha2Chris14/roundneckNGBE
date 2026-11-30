<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class NotificationTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["is_active" => "boolean", "is_transactional" => "boolean"];
    }
}
