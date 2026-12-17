<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItemExtra extends Model
{
    protected $table = 'order_item_extras';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }
}
