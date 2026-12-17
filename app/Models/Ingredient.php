<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ingredient extends Model
{
    protected $table = 'ingredients';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'min_stock' => 'decimal:3',
            'is_produced' => 'boolean',
            'last_unit_cost' => 'decimal:6',
            'active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(IngredientCategory::class, 'category_id');
    }

    public function presentations(): HasMany
    {
        return $this->hasMany(IngredientPresentation::class, 'ingredient_id');
    }

    public function stock(): HasMany
    {
        return $this->hasMany(InventoryStock::class, 'ingredient_id');
    }
}
