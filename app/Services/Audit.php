<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;

class Audit
{
    public function log(?User $user, string $action, string $entityType, ?int $entityId, ?array $old = null, ?array $new = null): void
    {
        AuditLog::query()->create([
            'branch_id' => $user?->branch_id,
            'user_id' => $user?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $old,
            'new_values' => $new,
            'ip' => request()?->ip(),
        ]);
    }
}
