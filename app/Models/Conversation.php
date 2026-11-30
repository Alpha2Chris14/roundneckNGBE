<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Conversation extends Model
{
    protected $guarded = [];
    protected $hidden = ["token"];

    protected function casts(): array
    {
        return ["last_message_at" => "datetime", "first_response_at" => "datetime", "resolved_at" => "datetime"];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, "assigned_to");
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy("id");
    }
}
