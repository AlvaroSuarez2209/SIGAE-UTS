<?php

use App\Enums\EmploymentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Segunda revisión de la directora, punto 5: renombra los valores que
 * tenían un error de nomenclatura ("1M" quería decir "11M") y agrega el
 * quinto tipo que faltaba, Tiempo completo 4M (antes solo existía Medio
 * tiempo 4M) — ver App\Enums\EmploymentType. Reversible: down() deshace
 * el renombre y quita la fila nueva, dejando el estado exactamente como
 * antes de aplicar esta migración.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('employment_type', 'tiempo_completo')->update(['employment_type' => 'tiempo_completo_11m']);
        DB::table('users')->where('employment_type', 'medio_tiempo_1m')->update(['employment_type' => 'medio_tiempo_11m']);

        DB::table('employment_type_hour_limits')->where('employment_type', 'tiempo_completo')->update(['employment_type' => 'tiempo_completo_11m']);
        DB::table('employment_type_hour_limits')->where('employment_type', 'medio_tiempo_1m')->update(['employment_type' => 'medio_tiempo_11m']);

        $now = now();

        DB::table('employment_type_hour_limits')->insert([
            'employment_type' => 'tiempo_completo_4m',
            'weekly_hour_limit' => 40,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (EmploymentType::cases() as $case) {
            DB::table('employment_type_hour_limits')
                ->where('employment_type', $case->value)
                ->update(['vigencia' => $case->vigenciaDescription()]);
        }
    }

    public function down(): void
    {
        DB::table('employment_type_hour_limits')->where('employment_type', 'tiempo_completo_4m')->delete();

        DB::table('users')->where('employment_type', 'tiempo_completo_11m')->update(['employment_type' => 'tiempo_completo']);
        DB::table('users')->where('employment_type', 'medio_tiempo_11m')->update(['employment_type' => 'medio_tiempo_1m']);

        DB::table('employment_type_hour_limits')->where('employment_type', 'tiempo_completo_11m')->update(['employment_type' => 'tiempo_completo', 'vigencia' => null]);
        DB::table('employment_type_hour_limits')->where('employment_type', 'medio_tiempo_11m')->update(['employment_type' => 'medio_tiempo_1m', 'vigencia' => null]);
        DB::table('employment_type_hour_limits')->where('employment_type', 'medio_tiempo_4m')->update(['vigencia' => null]);
        DB::table('employment_type_hour_limits')->where('employment_type', 'planta')->update(['vigencia' => null]);
    }
};
