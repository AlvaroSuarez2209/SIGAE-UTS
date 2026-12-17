<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 5 (revisores asignados y reparto), RF4-RF9: el "pool" de
 * revisores de un entregable — en modo Compartido (deliverables.
 * reviewer_sharing_mode) es directamente el nivel 0 de App\Services\
 * Reviews\ReviewerResolver; en modo Repartido es solo el conjunto de
 * candidatos válidos para deliverable_recipients.reviewer_id (ver esa
 * migración). assigned_by_user_id sostiene RF6/RF24 (quién lo asignó,
 * para el candado de coordinación y la auditoría) sin depender de que
 * ese usuario conserve el mismo rol después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliverable_reviewers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deliverable_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['deliverable_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverable_reviewers');
    }
};
