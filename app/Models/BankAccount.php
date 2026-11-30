<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class BankAccount extends Model
{
    protected $guarded = [];
    protected $hidden = [];

    protected function casts(): array
    {
        return ["account_number" => "encrypted", "is_active" => "boolean"];
    }
}
