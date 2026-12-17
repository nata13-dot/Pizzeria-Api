<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryZone extends Model
{
    protected $table = 'delivery_zones';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee' => 'decimal:2',
            'active' => 'boolean',
        ];
    }
}
