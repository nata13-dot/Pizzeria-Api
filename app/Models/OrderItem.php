<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    protected $table = 'order_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'half_and_half_price' => 'decimal:2',
            'extra_flavors_price' => 'decimal:2',
            'extras_price' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function flavors(): HasMany
    {
        return $this->hasMany(OrderItemFlavor::class, 'order_item_id');
    }

    public function extras(): HasMany
    {
        return $this->hasMany(OrderItemExtra::class, 'order_item_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'parent_item_id');
    }
}
