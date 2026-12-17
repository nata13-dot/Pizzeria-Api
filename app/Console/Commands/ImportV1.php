<?php

namespace App\Console\Commands;

use App\Services\V1Import;
use Illuminate\Console\Command;

/**
 * Pasa catálogo, insumos, recetas, extras, paquetes, zonas de reparto y ajustes del sistema anterior.
 * La conexión a la base anterior se configura con V1_DB_HOST, V1_DB_PORT, V1_DB_DATABASE, V1_DB_USERNAME y V1_DB_PASSWORD.
 */
class ImportV1 extends Command
{
    protected $signature = 'pizzeria:importar-v1 {--simular : Revisa todo y muestra el resultado sin guardar nada}';

    protected $description = 'Pasa el menú, insumos, recetas y ajustes del sistema anterior a una base nueva';

    public function handle(): int
    {
        $import = new V1Import(dryRun: (bool) $this->option('simular'));
        try {
            $import->run();
        } catch (\Throwable $e) {
            $this->error('No se importó nada. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($this->option('simular') ? 'Simulación terminada (no se guardó nada):' : 'Importación terminada:');
        foreach ($import->counts as $what => $n) {
            $this->line("  {$n} {$what}");
        }
        if ($import->warnings !== []) {
            $this->newLine();
            $this->warn('Para revisar:');
            foreach ($import->warnings as $warning) {
                $this->line("  • {$warning}");
            }
        }

        return self::SUCCESS;
    }
}
