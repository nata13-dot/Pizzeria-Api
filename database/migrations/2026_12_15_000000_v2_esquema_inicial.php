<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Esquema v2 completo. La fuente de verdad son los archivos de database/sql:
 * los mismos que se pueden ejecutar a mano en el servidor (ver su README).
 * Si el esquema ya existe porque se cargó a mano, esta migración no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && Schema::hasTable('branch_settings')) {
            return;
        }

        foreach (['03_esquema_v2.sql', '04_datos_iniciales_v2.sql'] as $file) {
            DB::unprepared((string) file_get_contents(database_path('sql/'.$file)));
        }
    }

    public function down(): void
    {
        // El esquema base no se revierte: para volver a empezar usa migrate:fresh.
    }
};
