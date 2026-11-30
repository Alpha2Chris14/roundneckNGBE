<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class WebhookEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["payload" => "array", "signature_valid" => "boolean", "processed_at" => "datetime"];
    }
}
