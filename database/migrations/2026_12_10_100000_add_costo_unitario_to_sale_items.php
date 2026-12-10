<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costo unitario del producto EN EL MOMENTO de la venta, para que la utilidad de un día pasado no cambie cuando
 * cambia el costo de la mercadería. Las ventas anteriores a esta migración quedan en NULL y el reporte de utilidad
 * usa el costo actual de la bodega marcándolas como "estimadas".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('costo_unitario', 14, 4)->nullable()->after('precio_unitario');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('costo_unitario');
        });
    }
};
