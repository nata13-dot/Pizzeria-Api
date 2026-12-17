<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Foto de cada especialidad (sabor), para elegirla con imagen en el punto de venta.
 * Las instalaciones nuevas ya la traen en database/sql/03_esquema_v2.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flavors') || Schema::hasColumn('flavors', 'image_path')) {
            return;
        }
        DB::statement("ALTER TABLE flavors ADD COLUMN image_path VARCHAR(255) NULL COMMENT 'Foto de la especialidad (disco public)' AFTER description");
    }

    public function down(): void
    {
        if (Schema::hasColumn('flavors', 'image_path')) {
            DB::statement('ALTER TABLE flavors DROP COLUMN image_path');
        }
    }
};
