<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Segunda revisión de la directora, punto 5: `duration_months` era
 * puramente informativo y no decía nada de cuándo empieza/termina cada
 * vinculación (p. ej. "4 meses" no dice si son los de la primera o la
 * segunda mitad del año) — se reemplaza por una columna de texto libre
 * con la vigencia tal como la describió la directora para cada tipo. El
 * texto en sí se llena en la migración de datos siguiente
 * (2026_12_08_000002), que también renombra los valores existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->string('vigencia')->nullable()->after('weekly_hour_limit');
        });

        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->dropColumn('duration_months');
        });
    }

    public function down(): void
    {
        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->unsignedInteger('duration_months')->nullable()->after('weekly_hour_limit');
        });

        // Restaura los valores originales de duration_months — en este
        // punto del rollback (después de 2026_12_08_000002::down()), los
        // nombres de employment_type ya volvieron a ser los de antes.
        DB::table('employment_type_hour_limits')->where('employment_type', 'medio_tiempo_1m')->update(['duration_months' => 1]);
        DB::table('employment_type_hour_limits')->where('employment_type', 'medio_tiempo_4m')->update(['duration_months' => 4]);

        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->dropColumn('vigencia');
        });
    }
};
