<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\LoyaltyMovement;
use App\Services\BusinessClock;
use App\Services\Loyalty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpirePoints extends Command
{
    protected $signature = 'pizzeria:vencer-puntos';

    protected $description = 'Quita los puntos de lealtad que ya vencieron';

    public function handle(Loyalty $loyalty, BusinessClock $clock): int
    {
        $branchId = Branch::query()->orderBy('id')->value('id');
        if (! $branchId) {
            return self::SUCCESS;
        }
        $today = $clock->today($branchId);
        $count = 0;
        LoyaltyMovement::query()->where('type', 'earn')->whereNotNull('expires_on')->where('expires_on', '<', $today)
            ->distinct()->orderBy('customer_id')->pluck('customer_id')
            ->each(function (int $customerId) use ($loyalty, $branchId, $today, &$count): void {
                if (DB::transaction(fn () => $loyalty->expireDue($branchId, $customerId, $today))) {
                    $count++;
                }
            });
        $this->info("Clientes con puntos vencidos: {$count}");

        return self::SUCCESS;
    }
}
