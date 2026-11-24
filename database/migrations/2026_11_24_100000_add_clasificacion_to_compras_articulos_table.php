<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ARTICULOS.CLASIFIC_ABC` en el catálogo de Compras.
 *
 * Es la clasificación A / B / C / D que Compras le asigna a mano a cada artículo en la ficha de
 * RP (pedido del 24/11/2026: una botonera "Clasificación" en el tablero). No confundir con el
 * Pareto del tablero, que se calcula solo por facturación. Una letra, o null si no está
 * clasificado: al 24/11/2026 los 5.242 artículos venían vacíos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras_articulos', function (Blueprint $table) {
            $table->string('clasificacion', 1)->nullable()->after('agru_1');
        });
    }

    public function down(): void
    {
        Schema::table('compras_articulos', function (Blueprint $table) {
            $table->dropColumn('clasificacion');
        });
    }
};
