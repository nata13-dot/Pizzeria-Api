<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SizeExtra extends Model
{
    protected $table = 'size_extras';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'active' => 'boolean',
        ];
    }

    public function extra(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'extra_id');
    }

    public function size(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class, 'size_id');
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(SizeExtraRecipeItem::class, 'size_extra_id');
    }
}
