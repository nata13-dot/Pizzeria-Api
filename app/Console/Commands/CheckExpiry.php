<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Ingredient;
use App\Services\StockAlerts;
use Illuminate\Console\Command;

class CheckExpiry extends Command
{
    protected $signature = 'pizzeria:revisar-inventario';

    protected $description = 'Revisa caducidades y existencias bajas y avisa al administrador';

    public function handle(StockAlerts $alerts): int
    {
        foreach (Branch::query()->where('active', true)->pluck('id') as $branchId) {
            $alerts->checkExpiry($branchId);
            Ingredient::query()->where('active', true)->where('min_stock', '>', 0)->pluck('id')
                ->chunk(200)->each(fn ($ids) => $alerts->evaluateLevels($branchId, $ids->all()));
        }

        return self::SUCCESS;
    }
}
