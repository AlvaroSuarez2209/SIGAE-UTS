<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segunda revisión de la directora, punto 5: al final de la distribución
 * semanal, Coordinación puede fijar UNA sola fracción adicional (15 o 30
 * minutos) sobre el total de horas del docente en el periodo — una fila
 * por docente+periodo, nunca por actividad (ver App\Services\Distribution\
 * HourBudget y App\Livewire\Distribution\AssignmentForm::saveExtraMinutes(),
 * que la deja fija una vez creada: no se puede editar después).
 * `extra_minutes` se valida en PHP a uno de [0, 15, 30] (ver
 * AssignmentForm) — sin CHECK en la base de datos, mismo criterio que el
 * resto del esquema de este proyecto (ver docs/diccionario-datos.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_period_extra_minutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('academic_period_id')->constrained('academic_periods')->cascadeOnDelete();
            $table->unsignedSmallInteger('extra_minutes');
            $table->timestamps();

            $table->unique(['user_id', 'academic_period_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_period_extra_minutes');
    }
};
