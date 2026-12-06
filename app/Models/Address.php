<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Address extends Model
{
    protected $fillable = ['label', 'first_name', 'last_name', 'phone', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'latitude', 'longitude', 'is_default_shipping', 'is_default_billing'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'is_default_shipping' => 'boolean', 'is_default_billing' => 'boolean'];
    }
}
