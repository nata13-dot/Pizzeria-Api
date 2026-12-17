<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BranchSetting extends Model
{
    protected $table = 'branch_settings';

    protected $guarded = [];

    protected $primaryKey = 'branch_id';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'half_and_half_price' => 'decimal:2',
            'show_prices_in_kitchen' => 'boolean',
            'courtesy_requires_admin' => 'boolean',
            'allow_sale_without_stock' => 'boolean',
            'loyalty_enabled' => 'boolean',
            'loyalty_amount_per_point' => 'decimal:2',
            'loyalty_point_value' => 'decimal:2',
        ];
    }
}
