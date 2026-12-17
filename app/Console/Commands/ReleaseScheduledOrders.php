<?php

namespace App\Console\Commands;

use App\Services\Orders;
use Illuminate\Console\Command;

class ReleaseScheduledOrders extends Command
{
    protected $signature = 'pizzeria:avisar-programados';

    protected $description = 'Manda a cocina los pedidos programados cuya hora ya está cerca';

    public function handle(Orders $orders): int
    {
        $count = $orders->releaseScheduled();
        if ($count > 0) {
            $this->info("{$count} pedido(s) enviados a cocina.");
        }

        return self::SUCCESS;
    }
}
