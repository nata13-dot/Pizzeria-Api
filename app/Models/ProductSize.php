<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductSize extends Model
{
    protected $table = 'product_sizes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'extra_flavor_price' => 'decimal:2',
            'included_flavors' => 'integer',
            'allows_half_and_half' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(SizeRecipeItem::class, 'size_id');
    }

    public function sizeExtras(): HasMany
    {
        return $this->hasMany(SizeExtra::class, 'size_id');
    }
}
