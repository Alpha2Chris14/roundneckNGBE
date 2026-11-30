<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;


class Address extends Model
{
    protected $fillable = ["label","first_name","last_name","phone","line1","line2","city","region","postal_code","country","is_default_shipping","is_default_billing"];

    protected function casts(): array
    {
        return ["is_default_shipping" => "boolean", "is_default_billing" => "boolean"];
    }
}
