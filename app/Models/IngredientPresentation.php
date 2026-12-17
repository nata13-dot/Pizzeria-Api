<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IngredientPresentation extends Model
{
    protected $table = 'ingredient_presentations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'content_quantity' => 'decimal:3',
            'last_price' => 'decimal:2',
            'active' => 'boolean',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class, 'ingredient_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
