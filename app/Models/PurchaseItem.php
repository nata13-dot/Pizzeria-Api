<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PurchaseItem extends Model
{
    protected $table = 'purchase_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'presentation_quantity' => 'decimal:3',
            'quantity' => 'decimal:3',
            'total_cost' => 'decimal:2',
            'unit_cost' => 'decimal:6',
            'expires_on' => 'date:Y-m-d',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class, 'ingredient_id');
    }

    public function presentation(): BelongsTo
    {
        return $this->belongsTo(IngredientPresentation::class, 'presentation_id');
    }

    public function batch(): HasOne
    {
        return $this->hasOne(InventoryBatch::class, 'purchase_item_id');
    }
}
