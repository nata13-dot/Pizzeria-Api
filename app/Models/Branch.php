<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Branch extends Model
{
    protected $table = 'branches';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function settings(): HasOne
    {
        return $this->hasOne(BranchSetting::class, 'branch_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(BusinessProfile::class, 'branch_id');
    }
}
