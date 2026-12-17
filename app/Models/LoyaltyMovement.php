<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyMovement extends Model
{
    protected $table = 'loyalty_movements';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'points' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'expires_on' => 'date:Y-m-d',
            'created_at' => 'datetime',
        ];
    }
}
