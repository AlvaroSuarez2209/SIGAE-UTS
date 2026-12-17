<?php

use App\Enums\EmploymentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 4 (quién entrega), RF1: agrega la vinculación Cátedra (ver
 * App\Enums\EmploymentType) a los topes de horas. A diferencia de los otros
 * 5 tipos, Cátedra admite un aviso NO bloqueante antes del tope real — de
 * ahí `warning_hour_limit`, nullable (solo Cátedra lo usa hoy; el resto
 * sigue bloqueando directo en `weekly_hour_limit`, sin aviso previo). Los
 * valores iniciales (20 tope / 12 aviso) son PROVISIONALES hasta que la
 * directora los confirme, mismo criterio que la migración original
 * 2026_11_06_000003.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->unsignedInteger('warning_hour_limit')->nullable()->after('weekly_hour_limit');
        });

        DB::table('employment_type_hour_limits')->insert([
            'employment_type' => EmploymentType::Catedra->value,
            'weekly_hour_limit' => 20,
            'warning_hour_limit' => 12,
            'vigencia' => EmploymentType::Catedra->vigenciaDescription(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('employment_type_hour_limits')->where('employment_type', EmploymentType::Catedra->value)->delete();

        Schema::table('employment_type_hour_limits', function (Blueprint $table) {
            $table->dropColumn('warning_hour_limit');
        });
    }
};
