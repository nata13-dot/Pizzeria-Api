<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessProfile extends Model
{
    protected $table = 'business_profiles';

    protected $guarded = [];

    protected $primaryKey = 'branch_id';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'social_links' => 'array',
        ];
    }
}
