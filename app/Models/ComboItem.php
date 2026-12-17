<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ComboItem extends Model
{
    protected $table = 'combo_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'restrict_flavors' => 'boolean',
            'allows_extras' => 'boolean',
        ];
    }

    public function size(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class, 'size_id');
    }

    public function flavors(): BelongsToMany
    {
        return $this->belongsToMany(Flavor::class, 'combo_item_flavors');
    }
}
