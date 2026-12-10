<?php

namespace App\Services\AdminImport;

use App\Enums\RoleName;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Import\ColumnGuide;
use App\Services\Import\ColumnRequirement;
use App\Services\Import\SharedColumnGuides;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Importación masiva propia del Administrador (Administración > Usuarios >
 * Importar administradores/coordinadores) — revisión de la directora,
 * punto 7, corregida tras pruebas manuales (puntos 3 y 6): las columnas de
 * cada plantilla deben ser las mismas que los campos de su formulario de
 * creación (UserForm ya pide tipo de documento, documento y programa de
 * adscripción a CUALQUIER rol, nunca solo a Docente/Líder — solo
 * employment_type queda fuera de esta plantilla, porque ese campo sí es
 * exclusivo de Docente/Líder). Mismo patrón que
 * App\Services\TeacherImport\TeacherImportService (del que esta clase
 * copia la lógica de documento/programa casi al detalle), sin la columna
 * opcional de vinculación.
 */
class AdminImportService
{
    public const MAX_ROWS = 500;

    // Mismo criterio que TeacherImportService::DOCUMENT_TYPES — whitelist
    // de validación cruda del archivo, separada de App\Enums\DocumentType
    // (que es solo presentación).
    public const DOCUMENT_TYPES = ['CC', 'CE', 'TI', 'PA'];

    public const ACTIVE_VALUES = ['activo', 'inactivo'];

    /** @var array<int, RoleName> */
    public const ALLOWED_ROLES = [RoleName::Administrator, RoleName::Coordination];

    public const REQUIRED_HEADERS = [
        'tipo_documento',
        'numero_documento',
        'nombre_completo',
        'correo_institucional',
        'codigo_programa',
        'roles',
        'estado',
    ];

    /**
     * Mismo criterio que TeacherImportService::columnGuides() — ver
     * App\Services\Import\ColumnGuide.
     *
     * @return list<ColumnGuide>
     */
    public static function columnGuides(): array
    {
        $shared = SharedColumnGuides::base();

        return [
            $shared['tipo_documento'],
            $shared['numero_documento'],
            $shared['nombre_completo'],
            $shared['correo_institucional'],
            $shared['codigo_programa'],
            new ColumnGuide(
                header: 'roles',
                requirement: ColumnRequirement::Required,
                notice: 'Administrador, Coordinación o ambos',
                whatToWrite: 'Administrador, Coordinación, o ambos separados por coma.',
                example: 'Coordinación',
                commonError: 'Escribir Docente, Líder o Auditor (no se permiten aquí).',
            ),
            $shared['estado'],
        ];
    }

    /**
     * Ver TeacherImportService::rejectionReasons() — mismo criterio.
     *
     * @return list<array{message: string, fix: string}>
     */
    public static function rejectionReasons(): array
    {
        return [
            ['message' => 'Una columna obligatoria está vacía, o su valor no pasa su regla de formato (ej. un correo sin "@").', 'fix' => 'Revisa la columna que señala el error y compárala con "Qué escribir" en la tabla anterior.'],
            ['message' => 'El número de documento está duplicado dentro del archivo.', 'fix' => 'Verifica que cada persona aparezca una sola vez; borra o corrige la fila repetida.'],
            ['message' => 'El correo institucional está duplicado dentro del archivo.', 'fix' => 'Verifica que cada persona aparezca una sola vez; borra o corrige la fila repetida.'],
            ['message' => 'El código de programa "<valor>" no existe en los programas académicos registrados.', 'fix' => 'Escribe el nombre exacto de un programa activo de Catálogos > Programas académicos.'],
            ['message' => 'El rol "<valor>" no es válido para esta importación (solo se permite Administrador y/o Coordinación).', 'fix' => 'Usa solo Administrador y/o Coordinación, separados por coma si es más de uno.'],
            ['message' => 'El número de documento y el correo corresponden a usuarios distintos ya registrados.', 'fix' => 'Revisa que el documento y el correo correspondan a la misma persona ya existente, o usa datos nuevos.'],
        ];
    }

    /**
     * Los escenarios de ejemplo de "Ejemplo de fila completa" en
     * AdminImportInstructionsSheet — valores en el mismo orden que
     * columnGuides(). No se usan en la fila de ejemplo real de
     * AdminImportTemplateDataSheet.
     *
     * @return list<array{label: string, values: array<string, string>}>
     */
    public static function exampleScenarios(): array
    {
        return [
            [
                'label' => 'Administrador',
                'values' => [
                    'tipo_documento' => 'CC',
                    'numero_documento' => '1000500060',
                    'nombre_completo' => 'Sandra Pardo Molina',
                    'correo_institucional' => 'sandra.pardo@uts.edu.co',
                    'codigo_programa' => 'Ingeniería de Sistemas',
                    'roles' => 'Administrador',
                    'estado' => 'Activo',
                ],
            ],
            [
                'label' => 'Coordinación',
                'values' => [
                    'tipo_documento' => 'CC',
                    'numero_documento' => '1000600070',
                    'nombre_completo' => 'Jorge Peña Vargas',
                    'correo_institucional' => 'jorge.pena@uts.edu.co',
                    'codigo_programa' => 'Ingeniería de Sistemas',
                    'roles' => 'Coordinación',
                    'estado' => 'Activo',
                ],
            ],
        ];
    }

    /**
     * @param  Collection<int, Collection<string, mixed>>  $rows
     * @param  int  $firstRowNumber  ver TeacherImportService::validateRows().
     * @return array<int, array<string, mixed>>
     */
    public function validateRows(Collection $rows, int $firstRowNumber = 2): array
    {
        $normalizedRows = $rows->values()->map(fn ($row) => $this->normalizeRawRow($row->toArray()));

        $documentCounts = $normalizedRows->countBy(fn ($row) => $this->normalizeExact($row['numero_documento']));
        $emailCounts = $normalizedRows->countBy(fn ($row) => $this->normalizeExact($row['correo_institucional']));

        // Cuadro de seguimiento, punto 13: mismo fix que
        // TeacherImportService::validateRows() — un programa inactivo no
        // debe poder asignarse desde esta importación, igual que
        // ProgramUnit::active() (HasActiveScope) en el resto del sistema.
        $programUnits = ProgramUnit::query()->where('is_active', true)->pluck('name', 'id');
        $roleLabels = Role::query()->pluck('label', 'name');

        return $normalizedRows
            ->map(fn ($data, $index) => $this->validateRow($index + $firstRowNumber, $data, $documentCounts, $emailCounts, $programUnits, $roleLabels))
            ->all();
    }

    private function normalizeRawRow(array $raw): array
    {
        return [
            'tipo_documento' => Str::upper(trim((string) ($raw['tipo_documento'] ?? ''))),
            'numero_documento' => trim((string) ($raw['numero_documento'] ?? '')),
            'nombre_completo' => trim((string) ($raw['nombre_completo'] ?? '')),
            'correo_institucional' => trim((string) ($raw['correo_institucional'] ?? '')),
            'codigo_programa' => trim((string) ($raw['codigo_programa'] ?? '')),
            'roles' => trim((string) ($raw['roles'] ?? '')),
            'estado' => Str::lower(trim((string) ($raw['estado'] ?? ''))),
        ];
    }

    private function validateRow(int $rowNumber, array $data, Collection $documentCounts, Collection $emailCounts, Collection $programUnits, Collection $roleLabels): array
    {
        $validator = Validator::make($data, [
            'tipo_documento' => ['required', Rule::in(self::DOCUMENT_TYPES)],
            'numero_documento' => ['required', 'string', 'max:50'],
            'nombre_completo' => ['required', 'string', 'max:255'],
            'correo_institucional' => ['required', 'email', 'max:255'],
            'codigo_programa' => ['required', 'string'],
            'roles' => ['required', 'string'],
            'estado' => ['required', Rule::in(self::ACTIVE_VALUES)],
        ]);

        $errors = $validator->fails() ? $validator->errors()->all() : [];

        if ($this->normalizeExact($data['numero_documento']) !== ''
            && ($documentCounts[$this->normalizeExact($data['numero_documento'])] ?? 0) > 1) {
            $errors[] = 'El número de documento está duplicado dentro del archivo.';
        }

        if ($this->normalizeExact($data['correo_institucional']) !== ''
            && ($emailCounts[$this->normalizeExact($data['correo_institucional'])] ?? 0) > 1) {
            $errors[] = 'El correo institucional está duplicado dentro del archivo.';
        }

        $programUnitId = null;

        if ($data['codigo_programa'] !== '') {
            $programUnitId = $this->matchByNormalizedName($programUnits, $data['codigo_programa']);

            if ($programUnitId === null) {
                $errors[] = "El código de programa \"{$data['codigo_programa']}\" no existe en los programas académicos registrados.";
            }
        }

        $resolvedRoleNames = [];

        if ($data['roles'] !== '') {
            foreach (explode(',', $data['roles']) as $piece) {
                $piece = trim($piece);

                if ($piece === '') {
                    continue;
                }

                $roleName = $this->matchAllowedRole($piece, $roleLabels);

                if ($roleName === null) {
                    $errors[] = "El rol \"{$piece}\" no es válido para esta importación (solo se permite Administrador y/o Coordinación).";
                } elseif (! in_array($roleName, $resolvedRoleNames, true)) {
                    $resolvedRoleNames[] = $roleName;
                }
            }
        }

        $row = [
            'row_number' => $rowNumber,
            'data' => $data,
            'errors' => $errors,
            'action' => null,
            'existing_user_id' => null,
            'resolved_role_names' => $resolvedRoleNames,
            'resolved_program_unit_id' => $programUnitId,
            'is_active' => $data['estado'] === 'activo',
        ];

        if ($errors !== []) {
            $row['action'] = 'reject';

            return $row;
        }

        $this->resolveAction($row);

        return $row;
    }

    /**
     * Se llama tanto en la vista previa como de nuevo justo antes de
     * escribir (ver commit()), igual que TeacherImportService::resolveAction().
     */
    private function resolveAction(array &$row): void
    {
        $data = $row['data'];

        $byDocument = User::where('document_number', $data['numero_documento'])->first();
        $byEmail = User::whereRaw('lower(email) = ?', [Str::lower($data['correo_institucional'])])->first();

        if ($byDocument && $byEmail && $byDocument->id !== $byEmail->id) {
            $row['errors'][] = 'El número de documento y el correo corresponden a usuarios distintos ya registrados.';
            $row['action'] = 'reject';

            return;
        }

        $existing = $byDocument ?: $byEmail;

        if (! $existing) {
            $row['action'] = 'create';

            return;
        }

        $row['existing_user_id'] = $existing->id;

        $currentRoleNames = $existing->roles->pluck('name')->sort()->values()->all();
        $incomingRoleNames = collect($row['resolved_role_names'])->sort()->values()->all();

        $noChanges = $existing->name === $data['nombre_completo']
            && $existing->document_type === $data['tipo_documento']
            && $existing->program_unit_id === $row['resolved_program_unit_id']
            && $existing->is_active === $row['is_active']
            && $currentRoleNames === $incomingRoleNames;

        $row['action'] = $noChanges ? 'skip' : 'update';
    }

    private function normalizeExact(string $value): string
    {
        return Str::lower(trim($value));
    }

    private function normalizeLoose(string $value): string
    {
        return Str::lower(Str::ascii(trim($value)));
    }

    private function matchByNormalizedName(Collection $namesById, string $value): ?int
    {
        $needle = $this->normalizeLoose($value);

        foreach ($namesById as $id => $name) {
            if ($this->normalizeLoose($name) === $needle) {
                return $id;
            }
        }

        return null;
    }

    private function matchAllowedRole(string $value, Collection $labelsByName): ?string
    {
        $needle = $this->normalizeLoose($value);

        foreach (self::ALLOWED_ROLES as $role) {
            $label = $labelsByName[$role->value] ?? $role->label();

            if ($this->normalizeLoose($label) === $needle || $this->normalizeLoose($role->value) === $needle) {
                return $role->value;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  salida de validateRows()
     * @return array{created: int, updated: int, skipped: int, rejected: int, rejected_rows: array}
     */
    public function commit(array $rows): array
    {
        $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0, 'rejected_rows' => []];

        foreach ($rows as $row) {
            if ($row['errors'] !== []) {
                $summary['rejected']++;
                $summary['rejected_rows'][] = $row;

                continue;
            }

            // Revalida contra el estado actual de la base de datos — no
            // contra la vista previa, que pudo quedar desactualizada.
            $this->resolveAction($row);

            if ($row['errors'] !== []) {
                $summary['rejected']++;
                $summary['rejected_rows'][] = $row;

                continue;
            }

            if ($row['action'] === 'skip') {
                $summary['skipped']++;

                continue;
            }

            try {
                $action = DB::transaction(fn () => $this->commitRow($row));
            } catch (\Throwable) {
                $row['errors'][] = 'No se pudo guardar esta fila por un error inesperado.';
                $summary['rejected']++;
                $summary['rejected_rows'][] = $row;

                continue;
            }

            if ($action === 'create') {
                $summary['created']++;
                // Fuera de la transacción a propósito: nunca disparar un
                // efecto externo (correo) dentro de una transacción que
                // podría revertirse.
                Password::sendResetLink(['email' => $row['data']['correo_institucional']]);
            } else {
                $summary['updated']++;
            }
        }

        return $summary;
    }

    private function commitRow(array $row): string
    {
        $data = $row['data'];

        $attributes = [
            'name' => $data['nombre_completo'],
            'document_number' => $data['numero_documento'],
            'document_type' => $data['tipo_documento'],
            'email' => $data['correo_institucional'],
            'program_unit_id' => $row['resolved_program_unit_id'],
            'is_active' => $row['is_active'],
        ];

        if ($row['existing_user_id']) {
            $user = User::findOrFail($row['existing_user_id']);
            $user->update($attributes);
            $action = 'update';
        } else {
            $attributes['password'] = Hash::make(Str::random(40));
            $user = User::create($attributes);
            $action = 'create';
        }

        $roleIds = Role::whereIn('name', $row['resolved_role_names'])->pluck('id');
        $user->roles()->sync($roleIds);

        return $action;
    }
}
