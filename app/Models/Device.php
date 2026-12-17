<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Device extends Model
{
    protected $table = 'devices';

    protected $guarded = [];

    protected $hidden = ['fcm_token'];

    protected function casts(): array
    {
        return [
            'muted_events' => 'array',
            'active' => 'boolean',
            'last_seen_at' => 'datetime',
            'token_failed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
