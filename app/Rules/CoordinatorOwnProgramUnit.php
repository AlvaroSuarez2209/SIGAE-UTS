<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Ajustes 15-dic, prompt 1: Coordinación solo puede guardar
 * program_unit_id = su propio programa de adscripción (nunca otro, y
 * nunca si no tiene uno asignado) — Administrador nunca se restringe,
 * ver User::isRestrictedToOwnProgramUnit(). Un único punto reutilizado
 * por LeadershipForm, AssignmentForm y UserForm; fails() se reutiliza
 * directamente (sin pasar por el Validator) en TeacherImportService,
 * que necesita decidir fila por fila con su propio texto de error.
 */
class CoordinatorOwnProgramUnit implements ValidationRule
{
    public function __construct(private readonly User $actor) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::fails($this->actor, $value === null || $value === '' ? null : (int) $value)) {
            $fail('Solo puedes gestionar información de tu propio programa.');
        }
    }

    /**
     * true si $actor está restringido a su propio programa y
     * $programUnitId no coincide con él — incluyendo cuando $actor no
     * tiene ningún programa asignado (program_unit_id null nunca
     * "coincide" con nada, ni siquiera con otro null).
     */
    public static function fails(User $actor, ?int $programUnitId): bool
    {
        if (! $actor->isRestrictedToOwnProgramUnit()) {
            return false;
        }

        return $actor->program_unit_id === null || $programUnitId !== $actor->program_unit_id;
    }
}
