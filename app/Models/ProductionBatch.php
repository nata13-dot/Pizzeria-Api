<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionBatch extends Model
{
    protected $table = 'production_batches';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'batches' => 'decimal:3',
            'output_quantity' => 'decimal:3',
            'unit_cost' => 'decimal:6',
            'produced_at' => 'datetime',
            'expires_on' => 'date:Y-m-d',
        ];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(ProductionRecipe::class, 'production_recipe_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
