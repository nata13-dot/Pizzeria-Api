<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Flavor extends Model
{
    protected $table = 'flavors';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'base_only' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(FlavorRecipeItem::class, 'flavor_id');
    }
}
