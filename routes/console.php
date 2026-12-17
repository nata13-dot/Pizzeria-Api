<?php

use Illuminate\Support\Facades\Schedule;

// Requiere en el servidor:  * * * * * cd /ruta/api && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('pizzeria:avisar-programados')->everyMinute()->withoutOverlapping();
Schedule::command('pizzeria:revisar-inventario')->hourly()->withoutOverlapping();
Schedule::command('pizzeria:vencer-puntos')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
