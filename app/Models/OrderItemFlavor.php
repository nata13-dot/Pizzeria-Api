<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItemFlavor extends Model
{
    protected $table = 'order_item_flavors';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'fraction' => 'decimal:4',
        ];
    }
}
