<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Post extends Model
{
    use SoftDeletes;

    protected $guarded = [];
    protected $hidden = ["preview_token"];

    protected function casts(): array
    {
        return ["tags" => "array", "related_product_ids" => "array", "published_at" => "datetime"];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, "author_id");
    }

    public function scopePublished($q)
    {
        return $q->where("status", "published")->where("published_at", "<=", now());
    }
}
