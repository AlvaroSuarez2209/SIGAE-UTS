<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component;
use App\Models\ProgramUnit;
use App\Models\User;

/**
 * Ajustes del 15 de diciembre, prompt 2: orden global en el que debería
 * configurarse el sistema por primera vez, deducido de las dependencias
 * reales del código (claves foráneas no nulas y validaciones), no de un
 * criterio visual. El orden es uno solo para todas las pantallas (no
 * reinicia por sección) porque hay dependencias que cruzan de una sección
 * a otra — p. ej. Asignaciones (Gestión académica) exige que ya existan
 * Actividades y Programas (Catálogos).
 *
 * | # | Pantalla | Necesita antes |
 * |---|----------|-----------------|
 * | 1 | Programas | — |
 * | 2 | Componentes | — |
 * | 3 | Subcomponentes | Componentes (`subcomponents.component_id`, no nulo) |
 * | 4 | Actividades | Componentes (`activities.component_id`, no nulo) |
 * | 5 | Compromisos transversales | — |
 * | 6 | Periodos | — |
 * | 7 | Usuarios | — (programa de adscripción es opcional: `users.program_unit_id` nulo) |
 * | 8 | Asignaciones (Distribución) | Periodos, Actividades, Programas, Usuarios docentes (`teacher_assignments`: ninguna de esas 4 columnas es nula) |
 * | 9 | Liderazgos | Periodos, Programas, Usuarios líderes (`leaderships`: actividad sí es opcional) |
 * | 10 | Plantillas de entregables | — |
 * | 11 | Entregables | Periodos (`deliverables.academic_period_id`, no nulo; actividad o compromiso transversal es una elección, no un requisito fijo) |
 *
 * Pantallas de uso diario (Mi panel, Mis entregables, Revisión, Reportes),
 * de solo lectura (Vista jerárquica) o sin dependencias que valga la pena
 * señalar (Topes de horas, Auditoría, Identidad institucional) quedan
 * fuera a propósito: no aparecen en el menú con insignia ni muestran el
 * aviso de "Paso N".
 */
class SetupSteps
{
    /**
     * @return array<string, array{order: int, label: string, requires?: callable(): (array{label: string, route: string}|null)}>
     */
    private static function definitions(): array
    {
        return [
            'catalogs.program-units' => [
                'order' => 1,
                'label' => 'Programas',
            ],
            'catalogs.components' => [
                'order' => 2,
                'label' => 'Componentes',
            ],
            'catalogs.subcomponents' => [
                'order' => 3,
                'label' => 'Subcomponentes',
                'requires' => fn () => Component::query()->exists()
                    ? null
                    : ['label' => 'Componentes', 'route' => 'catalogs.components'],
            ],
            'catalogs.activities' => [
                'order' => 4,
                'label' => 'Actividades',
                'requires' => fn () => Component::query()->exists()
                    ? null
                    : ['label' => 'Componentes', 'route' => 'catalogs.components'],
            ],
            'catalogs.cross-cutting-commitments' => [
                'order' => 5,
                'label' => 'Compromisos transversales',
            ],
            'periods.index' => [
                'order' => 6,
                'label' => 'Periodos',
            ],
            'admin.users.index' => [
                'order' => 7,
                'label' => 'Usuarios',
            ],
            'distribution.index' => [
                'order' => 8,
                'label' => 'Asignaciones',
                'requires' => function () {
                    if (! AcademicPeriod::query()->exists()) {
                        return ['label' => 'Periodos', 'route' => 'periods.index'];
                    }
                    if (! Activity::query()->exists()) {
                        return ['label' => 'Actividades', 'route' => 'catalogs.activities'];
                    }
                    if (! ProgramUnit::query()->exists()) {
                        return ['label' => 'Programas', 'route' => 'catalogs.program-units'];
                    }
                    if (! self::usersWithRoleExist(RoleName::Teacher)) {
                        return ['label' => 'Usuarios (con rol Docente)', 'route' => 'admin.users.index'];
                    }

                    return null;
                },
            ],
            'leaderships.index' => [
                'order' => 9,
                'label' => 'Liderazgos',
                'requires' => function () {
                    if (! AcademicPeriod::query()->exists()) {
                        return ['label' => 'Periodos', 'route' => 'periods.index'];
                    }
                    if (! ProgramUnit::query()->exists()) {
                        return ['label' => 'Programas', 'route' => 'catalogs.program-units'];
                    }
                    if (! self::usersWithRoleExist(RoleName::Leader)) {
                        return ['label' => 'Usuarios (con rol Líder)', 'route' => 'admin.users.index'];
                    }

                    return null;
                },
            ],
            'deliverable-templates.index' => [
                'order' => 10,
                'label' => 'Plantillas de entregables',
            ],
            'deliverables.index' => [
                'order' => 11,
                'label' => 'Entregables',
                'requires' => fn () => AcademicPeriod::query()->exists()
                    ? null
                    : ['label' => 'Periodos', 'route' => 'periods.index'],
            ],
        ];
    }

    private static function usersWithRoleExist(RoleName $role): bool
    {
        return User::query()->whereHas('roles', fn ($q) => $q->where('name', $role->value))->exists();
    }

    public static function order(string $route): ?int
    {
        return self::definitions()[$route]['order'] ?? null;
    }

    /**
     * @return array{order: int, label: string, missing: array{label: string, route: string}|null}|null
     */
    public static function forRoute(string $route): ?array
    {
        $definition = self::definitions()[$route] ?? null;

        if (! $definition) {
            return null;
        }

        return [
            'order' => $definition['order'],
            'label' => $definition['label'],
            'missing' => isset($definition['requires']) ? ($definition['requires'])() : null,
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function orderedRoutes(): array
    {
        return array_map(fn ($definition) => $definition['order'], self::definitions());
    }
}
