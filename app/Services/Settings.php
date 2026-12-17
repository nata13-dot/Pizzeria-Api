<?php

namespace App\Services;

use App\Models\BranchSetting;

class Settings
{
    /** @var array<int, BranchSetting> */
    private array $cache = [];

    public function for(int $branchId): BranchSetting
    {
        return $this->cache[$branchId] ??= BranchSetting::query()->findOrFail($branchId);
    }

    public function forget(int $branchId): void
    {
        unset($this->cache[$branchId]);
    }
}
