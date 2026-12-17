<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionRecipe extends Model
{
    protected $table = 'production_recipes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'yield_quantity' => 'decimal:3',
            'active' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionRecipeItem::class, 'production_recipe_id');
    }

    public function output(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class, 'output_ingredient_id');
    }
}
