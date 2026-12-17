<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sabores que ya incluye el precio de un tamaño (ej. 24 alitas = 3 sabores).
 * Las instalaciones nuevas ya la traen en database/sql/03_esquema_v2.sql;
 * esto solo la agrega a bases creadas antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_sizes') || Schema::hasColumn('product_sizes', 'included_flavors')) {
            return;
        }
        DB::statement("ALTER TABLE product_sizes ADD COLUMN included_flavors TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Sabores que ya incluye el precio (ej. 24 alitas = 3)' AFTER max_flavors");
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_sizes', 'included_flavors')) {
            DB::statement('ALTER TABLE product_sizes DROP COLUMN included_flavors');
        }
    }
};
