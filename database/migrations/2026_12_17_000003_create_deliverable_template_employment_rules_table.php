<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 4 (quién entrega), RF8: misma matriz que
 * deliverable_employment_rules, pero para la plantilla — se copia al
 * entregable al elegirla (ver DeliverableForm::updatedTemplateId()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliverable_template_employment_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deliverable_template_id')->constrained('deliverable_templates')->cascadeOnDelete();
            $table->string('employment_type');
            $table->string('rule');
            $table->timestamps();

            $table->unique(['deliverable_template_id', 'employment_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverable_template_employment_rules');
    }
};
