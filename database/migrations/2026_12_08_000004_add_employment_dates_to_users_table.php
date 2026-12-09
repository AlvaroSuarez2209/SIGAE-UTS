<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segunda revisión de la directora, punto 5 (fase B): fechas de
 * vinculación del docente. Editables para cualquier tipo, pero solo
 * obligatorias en UserForm para los tipos de 4 meses (ver
 * App\Enums\EmploymentType::isFourMonth() y User::isEligibleRecipientOf(),
 * que las usa para filtrar destinatarios de entregables).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('employment_starts_at')->nullable()->after('employment_type');
            $table->date('employment_ends_at')->nullable()->after('employment_starts_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['employment_starts_at', 'employment_ends_at']);
        });
    }
};
