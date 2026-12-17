<?php

namespace App\Services\TeacherImport;

use App\Enums\EmploymentType;
use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Rules\CoordinatorOwnProgramUnit;
use App\Services\Import\ColumnGuide;
use App\Services\Import\ColumnRequirement;
use App\Services\Import\SharedColumnGuides;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Importación masiva de Docente/Líder/Auditor (Coordinación > Usuarios >
 * Importar docentes — revisión de la directora, punto 8: antes exclusiva de
 * Administración, con solo Docente/Líder). validateRows() solo lee y
 * valida — no escribe nada en la base de datos, es la vista previa.
 * commit() procesa las filas ya validadas, cada una en su propia
 * transacción, para que un fallo a mitad de camino no deje nada a medias ni
 * bloquee el resto del lote.
 *
 * Decisiones de diseño (ver diagnóstico, prioridad 2 de la directora):
 * - `roles` del archivo solo acepta Docente, Líder y/o Auditor — nunca
 *   Administrador ni Coordinación (ver App\Services\AdminImport\AdminImportService,
 *   su contraparte exclusiva de esos dos). Un archivo nunca debe poder
 *   crear administradores, aunque ese rol sí exista en la tabla `roles`.
 * - `codigo_programa` valida contra `program_units.name` (ningún catálogo
 *   del sistema tiene un campo "código" propio), comparado normalizado
 *   (minúsculas + sin tildes) — mismo criterio que
 *   App\Rules\CaseAccentInsensitiveUnique.
 * - Una fila cuyo documento o correo ya existe en el sistema se trata como
 *   actualización, no como duplicado rechazado — salvo que documento y
 *   correo apunten a dos usuarios ya existentes distintos (conflicto real,
 *   si se rechaza). Si los datos entrantes son idénticos a los ya
 *   guardados, se cuenta como "omitida", no como "actualizada".
 */
class TeacherImportService
{
    public const MAX_ROWS = 500;

    // Las etiquetas legibles de estos 4 códigos viven en App\Enums\DocumentType
    // (reutilizado por UserForm, "Mi perfil" y AuditLogPresenter) — se
    // mantienen separados de esta lista a propósito: esta es la whitelist de
    // validación cruda del archivo, el enum es solo presentación.
    public const DOCUMENT_TYPES = ['CC', 'CE', 'TI', 'PA'];

    public const ACTIVE_VALUES = ['activo', 'inactivo'];

    /**
     * Revisión de la directora, punto 8: se agrega Auditor — este
     * asistente, antes exclusivo de Administración, pasa a ser propio de
     * Coordinación (ver UserPolicy::importTeacherAccounts()), que gestiona
     * los 3 roles.
     *
     * @var array<int, RoleName>
     */
    public const ALLOWED_ROLES = [RoleName::Teacher, RoleName::Leader, RoleName::Auditor];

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
     * Revisión de la directora: columna opcional — a diferencia de
     * REQUIRED_HEADERS, un archivo sin esta columna sigue siendo válido
     * (ver EnsureHeadersPresent en TeacherImportWizard::preview(), que
     * solo exige REQUIRED_HEADERS). Vacía o ausente, el docente/líder
     * queda "Sin definir", el mismo estado válido que ya admite UserForm.
     */
    public const EMPLOYMENT_TYPE_HEADER = 'tipo_vinculacion';

    /**
     * Segunda revisión de la directora, punto 5 (fase C): 6 columnas más,
     * todas opcionales igual que EMPLOYMENT_TYPE_HEADER — vacías o
     * ausentes, la fila sigue siendo válida. Las 2 primeras acompañan a
     * tipo_vinculacion (obligatorias solo si esta resuelve a un tipo de 4
     * meses, ver validateRow()); las 4 siguientes son el bloque "¿Es
     * líder?", independiente del rol "Líder" de la columna `roles`: hoy
     * ese rol se puede marcar sin que quede configurado NINGÚN ámbito real
     * de responsabilidad (misional/proceso + periodo), que es justo lo que
     * resuelve este bloque — ver ensureLeadership().
     */
    public const EMPLOYMENT_STARTS_AT_HEADER = 'fecha_inicio_vinculacion';

    public const EMPLOYMENT_ENDS_AT_HEADER = 'fecha_fin_vinculacion';

    public const IS_LEADER_HEADER = 'es_lider';

    public const LEADERSHIP_PROGRAM_UNIT_HEADER = 'misional_o_proceso';

    public const LEADERSHIP_PERIOD_HEADER = 'periodo';

    public const LEADERSHIP_STARTS_AT_HEADER = 'fecha_desde';

    /**
     * @var array<int, string>
     */
    public const OPTIONAL_HEADERS = [
        self::EMPLOYMENT_TYPE_HEADER,
        self::EMPLOYMENT_STARTS_AT_HEADER,
        self::EMPLOYMENT_ENDS_AT_HEADER,
        self::IS_LEADER_HEADER,
        self::LEADERSHIP_PROGRAM_UNIT_HEADER,
        self::LEADERSHIP_PERIOD_HEADER,
        self::LEADERSHIP_STARTS_AT_HEADER,
    ];

    /**
     * Mejora de usabilidad de las plantillas: una guía por columna (nota
     * del encabezado, mensaje de entrada del desplegable y fila de la
     * tabla de "Instrucciones"), en el mismo orden que headings() — ver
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
                notice: 'Docente, Líder y/o Auditor, separados por coma',
                whatToWrite: 'Docente, Líder y/o Auditor. Si es más de uno, sepáralos por coma.',
                example: 'Docente',
                commonError: 'Escribir Administrador o Coordinación (no se permiten aquí).',
            ),
            $shared['estado'],
            new ColumnGuide(
                header: self::EMPLOYMENT_TYPE_HEADER,
                requirement: ColumnRequirement::Optional,
                notice: 'Elige de la lista. Vacío = Sin definir',
                whatToWrite: 'Planta, Tiempo completo 11M, Medio tiempo 11M, Tiempo completo 4M o Medio tiempo 4M. Puedes dejarla vacía.',
                example: 'Tiempo completo 11M',
                commonError: 'Escribir "11 meses" en vez de la opción exacta de la lista.',
            ),
            new ColumnGuide(
                header: self::EMPLOYMENT_STARTS_AT_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'AAAA-MM-DD. Obligatoria si es 4M',
                whatToWrite: 'Fecha de inicio de la vinculación, formato AAAA-MM-DD. Obligatoria solo si tipo_vinculacion es Tiempo completo 4M o Medio tiempo 4M.',
                example: '2026-02-01',
                commonError: 'Usar formato DD/MM/AAAA en vez de AAAA-MM-DD.',
            ),
            new ColumnGuide(
                header: self::EMPLOYMENT_ENDS_AT_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'AAAA-MM-DD. Obligatoria si es 4M. No antes del inicio',
                whatToWrite: 'Fecha de fin, formato AAAA-MM-DD. Obligatoria solo si tipo_vinculacion es de 4 meses; no puede ser anterior a fecha_inicio_vinculacion.',
                example: '2026-06-01',
                commonError: 'Poner una fecha anterior a fecha_inicio_vinculacion.',
            ),
            new ColumnGuide(
                header: self::IS_LEADER_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'Sí o No. Si es Sí, llena las 3 columnas siguientes',
                whatToWrite: 'Sí o No. Obligatoria solo si vas a designar un liderazgo desde esta fila (en ese caso debe ser Sí y exige las 3 columnas siguientes); si no, déjala vacía o en No.',
                example: 'Sí',
                commonError: 'Poner Sí sin diligenciar misional_o_proceso, periodo o fecha_desde.',
            ),
            new ColumnGuide(
                header: self::LEADERSHIP_PROGRAM_UNIT_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'Obligatoria si es_lider es Sí. Nombre exacto del programa',
                whatToWrite: 'Nombre exacto de un programa académico activo. Obligatoria solo si es_lider es Sí.',
                example: 'Ingeniería de Sistemas',
                commonError: 'Dejarla vacía cuando es_lider es Sí.',
            ),
            new ColumnGuide(
                header: self::LEADERSHIP_PERIOD_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'Obligatoria si es_lider es Sí. Nombre exacto del periodo',
                whatToWrite: 'Nombre exacto de un periodo académico en planeación o activo. Obligatoria solo si es_lider es Sí.',
                example: '2026-II',
                commonError: 'Escribir un periodo ya cerrado o archivado.',
            ),
            new ColumnGuide(
                header: self::LEADERSHIP_STARTS_AT_HEADER,
                requirement: ColumnRequirement::Conditional,
                notice: 'AAAA-MM-DD. Obligatoria si es_lider es Sí',
                whatToWrite: 'Fecha desde la que el liderazgo queda vigente, formato AAAA-MM-DD. Obligatoria solo si es_lider es Sí.',
                example: '2026-02-01',
                commonError: 'Dejarla vacía cuando es_lider es Sí.',
            ),
        ];
    }

    /**
     * Copia literal (con el valor variable reemplazado por "<valor>") de
     * los mensajes de error que de verdad puede producir validateRow() —
     * para el bloque "Errores que rechazan la fila" de
     * TeacherImportInstructionsSheet. No es exhaustiva con los mensajes
     * genéricos del Validator de Laravel (uno por cada columna
     * obligatoria vacía), que ya se explican en la columna "¿Obligatoria?"
     * de la tabla de columnGuides().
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
            ['message' => 'El rol "<valor>" no es válido para esta importación (solo se permite Docente, Líder y/o Auditor).', 'fix' => 'Usa solo Docente, Líder y/o Auditor, separados por coma si es más de uno.'],
            ['message' => 'El tipo de vinculación "<valor>" no es válido.', 'fix' => 'Elige una opción exacta de la lista desplegable de tipo_vinculacion.'],
            ['message' => 'La fecha de inicio o de fin de vinculación "<valor>" no es una fecha válida.', 'fix' => 'Usa el formato AAAA-MM-DD, por ejemplo 2026-02-01.'],
            ['message' => 'La fecha de fin de vinculación no puede ser anterior a la fecha de inicio.', 'fix' => 'Corrige las fechas para que fecha_fin_vinculacion sea igual o posterior a fecha_inicio_vinculacion.'],
            ['message' => 'La vinculación de 4 meses requiere fecha de inicio y fecha de fin de vinculación.', 'fix' => 'Diligencia ambas fechas cuando tipo_vinculacion sea Tiempo completo 4M o Medio tiempo 4M.'],
            ['message' => 'El valor "<valor>" de ¿Es líder? no es válido (debe ser Sí o No).', 'fix' => 'Escribe exactamente Sí o No en la columna es_lider.'],
            ['message' => 'es_lider es Sí pero falta (o no existe en el catálogo) la misional o proceso, el periodo o la fecha desde.', 'fix' => 'Diligencia las 3 columnas siguientes con valores que existan en los catálogos (programas activos, periodos en planeación o activos).'],
            ['message' => 'El número de documento y el correo corresponden a usuarios distintos ya registrados.', 'fix' => 'Revisa que el documento y el correo correspondan a la misma persona ya existente, o usa datos nuevos.'],
        ];
    }

    /**
     * Los 3 escenarios de ejemplo de "Ejemplo de fila completa" en
     * TeacherImportInstructionsSheet — valores en el mismo orden que
     * columnGuides(). No se usan en la fila de ejemplo real de
     * TeacherImportTemplateDataSheet (esa sigue teniendo una sola fila,
     * con el marcador de programa).
     *
     * @return list<array{label: string, values: array<string, string>}>
     */
    public static function exampleScenarios(): array
    {
        return [
            [
                'label' => 'Docente 11M, líder (todos los campos)',
                'values' => [
                    'tipo_documento' => 'CC',
                    'numero_documento' => '1000200030',
                    'nombre_completo' => 'Laura Gómez Ríos',
                    'correo_institucional' => 'laura.gomez@uts.edu.co',
                    'codigo_programa' => 'Ingeniería de Sistemas',
                    'roles' => 'Docente, Líder',
                    'estado' => 'Activo',
                    'tipo_vinculacion' => 'Tiempo completo 11M',
                    'fecha_inicio_vinculacion' => '2026-02-01',
                    'fecha_fin_vinculacion' => '2026-12-15',
                    'es_lider' => 'Sí',
                    'misional_o_proceso' => 'Ingeniería de Sistemas',
                    'periodo' => '2026-II',
                    'fecha_desde' => '2026-02-01',
                ],
            ],
            [
                'label' => 'Docente 4M, con fechas y sin liderazgo',
                'values' => [
                    'tipo_documento' => 'CC',
                    'numero_documento' => '1000300040',
                    'nombre_completo' => 'Carlos Ramírez Díaz',
                    'correo_institucional' => 'carlos.ramirez@uts.edu.co',
                    'codigo_programa' => 'Ingeniería de Sistemas',
                    'roles' => 'Docente',
                    'estado' => 'Activo',
                    'tipo_vinculacion' => 'Tiempo completo 4M',
                    'fecha_inicio_vinculacion' => '2026-02-01',
                    'fecha_fin_vinculacion' => '2026-06-01',
                    'es_lider' => '',
                    'misional_o_proceso' => '',
                    'periodo' => '',
                    'fecha_desde' => '',
                ],
            ],
            [
                'label' => 'Docente de planta, sin fechas',
                'values' => [
                    'tipo_documento' => 'CC',
                    'numero_documento' => '1000400050',
                    'nombre_completo' => 'Marta Silva Londoño',
                    'correo_institucional' => 'marta.silva@uts.edu.co',
                    'codigo_programa' => 'Ingeniería de Sistemas',
                    'roles' => 'Docente',
                    'estado' => 'Activo',
                    'tipo_vinculacion' => 'Planta',
                    'fecha_inicio_vinculacion' => '',
                    'fecha_fin_vinculacion' => '',
                    'es_lider' => '',
                    'misional_o_proceso' => '',
                    'periodo' => '',
                    'fecha_desde' => '',
                ],
            ],
        ];
    }

    /**
     * @param  Collection<int, Collection<string, mixed>>  $rows
     * @param  User  $actor  usuario que ejecuta la importación — Ajustes 15-dic, prompt 1: si es Coordinación (y no también Administrador), cada fila queda restringida a su propio programa (ver User::isRestrictedToOwnProgramUnit() y App\Rules\CoordinatorOwnProgramUnit::fails(), reutilizado aquí fuera del Validator de Laravel).
     * @param  int  $firstRowNumber  número de fila de Excel (1-based) de la primera fila de $rows — por defecto 2 (encabezados en la fila 1), pero puede venir más adelante cuando el asistente detectó los encabezados en otra fila (ver App\Services\Import\TemplateHeaderRowLocator, que es quien calcula este valor a partir del archivo real subido).
     * @return array<int, array<string, mixed>>
     */
    public function validateRows(Collection $rows, User $actor, int $firstRowNumber = 2): array
    {
        $normalizedRows = $rows->values()->map(fn ($row) => $this->normalizeRawRow($row->toArray()));

        $documentCounts = $normalizedRows->countBy(fn ($row) => $this->normalizeExact($row['numero_documento']));
        $emailCounts = $normalizedRows->countBy(fn ($row) => $this->normalizeExact($row['correo_institucional']));

        // Cuadro de seguimiento, punto 13: igual que ProgramUnit::active()
        // (HasActiveScope) en todos los demás selectores/listados/reportes
        // del sistema — un programa inactivo no debe poder asignarse desde
        // esta importación, aunque su nombre coincida exacto. Antes se
        // comparaba contra TODOS los programas (query() sin scope), así que
        // un codigo_programa que coincidiera con uno inactivo se aceptaba
        // igual, al contrario del formulario de un solo usuario
        // (UserForm, que ya solo ofrece los activos).
        $programUnits = ProgramUnit::query()->where('is_active', true)->pluck('name', 'id');
        $roleLabels = Role::query()->pluck('label', 'name');

        // Fase C: mismo criterio que LeadershipForm::save() — un liderazgo
        // solo se puede crear en un periodo en planeación o activo, nunca
        // en uno cerrado/archivado. Un periodo que exista pero esté
        // cerrado se trata igual que uno inexistente (ver validateRow()).
        $academicPeriods = AcademicPeriod::query()->whereIn('status', ['planning', 'active'])->pluck('name', 'id');

        return $normalizedRows
            ->map(fn ($data, $index) => $this->validateRow($index + $firstRowNumber, $data, $documentCounts, $emailCounts, $programUnits, $roleLabels, $academicPeriods, $actor))
            ->all();
    }

    private function normalizeRawRow(array $raw): array
    {
        $data = [
            'tipo_documento' => Str::upper(trim((string) ($raw['tipo_documento'] ?? ''))),
            'numero_documento' => trim((string) ($raw['numero_documento'] ?? '')),
            'nombre_completo' => trim((string) ($raw['nombre_completo'] ?? '')),
            'correo_institucional' => trim((string) ($raw['correo_institucional'] ?? '')),
            'codigo_programa' => trim((string) ($raw['codigo_programa'] ?? '')),
            'roles' => trim((string) ($raw['roles'] ?? '')),
            'estado' => Str::lower(trim((string) ($raw['estado'] ?? ''))),
        ];

        foreach (self::OPTIONAL_HEADERS as $header) {
            $data[$header] = trim((string) ($raw[$header] ?? ''));
        }

        return $data;
    }

    private function validateRow(int $rowNumber, array $data, Collection $documentCounts, Collection $emailCounts, Collection $programUnits, Collection $roleLabels, Collection $academicPeriods, User $actor): array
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
            } elseif (CoordinatorOwnProgramUnit::fails($actor, $programUnitId)) {
                $errors[] = "El código de programa \"{$data['codigo_programa']}\" no corresponde a tu propio programa; esta importación solo admite filas de tu programa.";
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
                    $errors[] = "El rol \"{$piece}\" no es válido para esta importación (solo se permite Docente, Líder y/o Auditor).";
                } elseif (! in_array($roleName, $resolvedRoleNames, true)) {
                    $resolvedRoleNames[] = $roleName;
                }
            }
        }

        // Columna opcional: vacía o ausente significa "no tocar este campo"
        // en una actualización (nunca "borrarlo") — employment_type_provided
        // distingue ambos casos; resolved_employment_type solo tiene
        // sentido cuando employment_type_provided es true. Ver
        // commitRow()/resolveAction().
        $resolvedEmploymentType = null;
        $employmentTypeProvided = false;
        $employmentTypeRaw = $data[self::EMPLOYMENT_TYPE_HEADER];

        if ($employmentTypeRaw !== '') {
            $employmentTypeProvided = true;
            $resolvedEmploymentType = $this->matchEmploymentType($employmentTypeRaw);

            if ($resolvedEmploymentType === null) {
                $allowedLabels = implode(', ', array_map(fn (EmploymentType $c) => $c->label(), EmploymentType::cases()));
                $errors[] = "El tipo de vinculación \"{$employmentTypeRaw}\" no es válido (valores permitidos: {$allowedLabels}).";
            }
        }

        // Fase C (ampliado en el prompt 4 a Cátedra): fechas de vinculación
        // — mismo criterio "opcional, nunca borra si se deja en blanco" que
        // tipo_vinculacion, pero obligatorias (ambas) cuando la fila resuelve
        // a un tipo "con fechas" (4 meses o Cátedra), mismo criterio que
        // UserForm::employmentTypeRequiresDates().
        $employmentStartsAtRaw = $data[self::EMPLOYMENT_STARTS_AT_HEADER];
        $employmentEndsAtRaw = $data[self::EMPLOYMENT_ENDS_AT_HEADER];
        $employmentStartsAtProvided = $employmentStartsAtRaw !== '';
        $employmentEndsAtProvided = $employmentEndsAtRaw !== '';
        $resolvedEmploymentStartsAt = null;
        $resolvedEmploymentEndsAt = null;

        if ($employmentStartsAtProvided) {
            $resolvedEmploymentStartsAt = $this->parseDate($employmentStartsAtRaw);

            if ($resolvedEmploymentStartsAt === null) {
                $errors[] = "La fecha de inicio de vinculación \"{$employmentStartsAtRaw}\" no es una fecha válida.";
            }
        }

        if ($employmentEndsAtProvided) {
            $resolvedEmploymentEndsAt = $this->parseDate($employmentEndsAtRaw);

            if ($resolvedEmploymentEndsAt === null) {
                $errors[] = "La fecha de fin de vinculación \"{$employmentEndsAtRaw}\" no es una fecha válida.";
            }
        }

        if ($resolvedEmploymentStartsAt !== null && $resolvedEmploymentEndsAt !== null
            && Carbon::parse($resolvedEmploymentEndsAt)->lt(Carbon::parse($resolvedEmploymentStartsAt))) {
            $errors[] = 'La fecha de fin de vinculación no puede ser anterior a la fecha de inicio.';
        }

        if ($resolvedEmploymentType !== null && EmploymentType::from($resolvedEmploymentType)->isDateBound()
            && (! $employmentStartsAtProvided || ! $employmentEndsAtProvided)) {
            $errors[] = 'La vinculación de 4 meses o Cátedra requiere fecha de inicio y fecha de fin de vinculación.';
        }

        // Fase C: "¿Es líder?" — independiente del rol "Líder" de la
        // columna `roles` (ver docblock de las constantes de cabecera):
        // "Sí" exige misional/proceso + periodo + fecha desde, resueltos
        // contra catálogos reales; "No" (o vacía) nunca crea liderazgo,
        // con un aviso no bloqueante si de todos modos llegaron valores en
        // esas 3 columnas (para que no parezcan ignorados en silencio).
        $warnings = [];
        $wantsLeadership = false;
        $leadershipProgramUnitId = null;
        $leadershipAcademicPeriodId = null;
        $resolvedLeadershipStartsAt = null;

        $isLeaderRaw = $data[self::IS_LEADER_HEADER];
        $leadershipProgramUnitRaw = $data[self::LEADERSHIP_PROGRAM_UNIT_HEADER];
        $leadershipPeriodRaw = $data[self::LEADERSHIP_PERIOD_HEADER];
        $leadershipStartsAtRaw = $data[self::LEADERSHIP_STARTS_AT_HEADER];
        $leadershipFieldsHaveLeftoverValues = $leadershipProgramUnitRaw !== '' || $leadershipPeriodRaw !== '' || $leadershipStartsAtRaw !== '';

        if ($isLeaderRaw !== '') {
            $normalizedIsLeader = $this->normalizeLoose($isLeaderRaw);

            if (! in_array($normalizedIsLeader, ['si', 'no'], true)) {
                $errors[] = "El valor \"{$isLeaderRaw}\" de ¿Es líder? no es válido (debe ser Sí o No).";
            } elseif ($normalizedIsLeader === 'si') {
                $wantsLeadership = true;

                if ($leadershipProgramUnitRaw === '') {
                    $errors[] = 'Para crear el liderazgo debes indicar la misional o proceso.';
                } else {
                    $leadershipProgramUnitId = $this->matchByNormalizedName($programUnits, $leadershipProgramUnitRaw);

                    if ($leadershipProgramUnitId === null) {
                        $errors[] = "La misional o proceso \"{$leadershipProgramUnitRaw}\" no existe entre los programas académicos activos.";
                    } elseif (CoordinatorOwnProgramUnit::fails($actor, $leadershipProgramUnitId)) {
                        $errors[] = "La misional o proceso \"{$leadershipProgramUnitRaw}\" no corresponde a tu propio programa; esta importación solo admite liderazgos de tu programa.";
                    }
                }

                if ($leadershipPeriodRaw === '') {
                    $errors[] = 'Para crear el liderazgo debes indicar el periodo.';
                } else {
                    $leadershipAcademicPeriodId = $this->matchByNormalizedName($academicPeriods, $leadershipPeriodRaw);

                    if ($leadershipAcademicPeriodId === null) {
                        $errors[] = "El periodo \"{$leadershipPeriodRaw}\" no existe entre los periodos en planeación o activos.";
                    }
                }

                if ($leadershipStartsAtRaw === '') {
                    $errors[] = 'Para crear el liderazgo debes indicar la fecha desde.';
                } else {
                    $resolvedLeadershipStartsAt = $this->parseDate($leadershipStartsAtRaw);

                    if ($resolvedLeadershipStartsAt === null) {
                        $errors[] = "La fecha desde \"{$leadershipStartsAtRaw}\" no es una fecha válida.";
                    }
                }
            } elseif ($leadershipFieldsHaveLeftoverValues) {
                $warnings[] = '¿Es líder? está en "No": se ignoraron la misional/proceso, el periodo y/o la fecha desde — no se creó ningún liderazgo.';
            }
        } elseif ($leadershipFieldsHaveLeftoverValues) {
            $warnings[] = '¿Es líder? está vacío: se ignoraron la misional/proceso, el periodo y/o la fecha desde — no se creó ningún liderazgo.';
        }

        $row = [
            'row_number' => $rowNumber,
            'data' => $data,
            'errors' => $errors,
            'warnings' => $warnings,
            'action' => null,
            'existing_user_id' => null,
            'resolved_role_names' => $resolvedRoleNames,
            'resolved_program_unit_id' => $programUnitId,
            'resolved_employment_type' => $resolvedEmploymentType,
            'employment_type_provided' => $employmentTypeProvided,
            'resolved_employment_starts_at' => $resolvedEmploymentStartsAt,
            'employment_starts_at_provided' => $employmentStartsAtProvided,
            'resolved_employment_ends_at' => $resolvedEmploymentEndsAt,
            'employment_ends_at_provided' => $employmentEndsAtProvided,
            'wants_leadership' => $wantsLeadership,
            'resolved_leadership_program_unit_id' => $leadershipProgramUnitId,
            'resolved_leadership_academic_period_id' => $leadershipAcademicPeriodId,
            'resolved_leadership_starts_at' => $resolvedLeadershipStartsAt,
            'is_active' => $data['estado'] === 'activo',
        ];

        if ($errors !== []) {
            $row['action'] = 'reject';

            return $row;
        }

        $this->resolveAction($row, $actor);

        return $row;
    }

    /**
     * Se llama tanto en la vista previa como de nuevo justo antes de
     * escribir (ver commit()) — entre una y otra, otro administrador pudo
     * haber creado un usuario conflictivo, así que no basta con confiar en
     * la acción resuelta en la vista previa.
     */
    private function resolveAction(array &$row, User $actor): void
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

        // Ajustes 15-dic, prompt 1: un usuario ya existente que pertenece a
        // otro programa queda fuera de esta importación para Coordinación
        // restringida — mismo criterio que UserPolicy::canManage(), que ya
        // bloquea esta misma edición desde UserForm. program_unit_id null
        // en el usuario existente nunca bloquea (es "sin programa", no
        // "otro programa").
        if ($existing->program_unit_id !== null && CoordinatorOwnProgramUnit::fails($actor, $existing->program_unit_id)) {
            $row['errors'][] = 'Este documento o correo ya pertenece a un usuario de otro programa; esta importación no permite modificarlo.';
            $row['action'] = 'reject';

            return;
        }

        $row['existing_user_id'] = $existing->id;

        $currentRoleNames = $existing->roles->pluck('name')->sort()->values()->all();
        // Fase C: "Es líder" = "Sí" garantiza el rol Líder sin importar lo
        // que traiga la columna `roles` (ver commitRow()) — se incluye
        // aquí también, o una fila que solo agrega esa garantía (sin
        // tocar ningún otro atributo) se marcaría "Sin cambios" y
        // commitRow() nunca llegaría a sincronizar roles ni a crear el
        // liderazgo.
        $incomingRoleNames = collect($row['resolved_role_names'])
            ->when($row['wants_leadership'], fn ($roles) => $roles->push(RoleName::Leader->value))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $noChanges = $existing->name === $data['nombre_completo']
            && $existing->document_type === $data['tipo_documento']
            && $existing->program_unit_id === $row['resolved_program_unit_id']
            && (! $row['employment_type_provided'] || $existing->employment_type === $row['resolved_employment_type'])
            && (! $row['employment_starts_at_provided'] || $this->sameDate($existing->employment_starts_at, $row['resolved_employment_starts_at']))
            && (! $row['employment_ends_at_provided'] || $this->sameDate($existing->employment_ends_at, $row['resolved_employment_ends_at']))
            && $existing->is_active === $row['is_active']
            && $currentRoleNames === $incomingRoleNames
            && $this->leadershipAlreadySatisfied($existing, $row);

        $row['action'] = $noChanges ? 'skip' : 'update';
    }

    private function sameDate(?\DateTimeInterface $existing, ?string $incoming): bool
    {
        return ($existing?->format('Y-m-d')) === $incoming;
    }

    /**
     * Si la fila no pide liderazgo, nunca es un obstáculo para "Sin
     * cambios". Si lo pide, solo lo es cuando ya existe un liderazgo
     * equivalente vigente (mismo criterio de ensureLeadership()) — de lo
     * contrario, aunque ningún atributo del usuario cambie, la fila debe
     * seguir resolviendo a "Actualizar" para que commitRow() se ejecute y
     * de verdad lo cree.
     */
    private function leadershipAlreadySatisfied(User $existing, array $row): bool
    {
        if (! $row['wants_leadership']) {
            return true;
        }

        return Leadership::where('user_id', $existing->id)
            ->where('program_unit_id', $row['resolved_leadership_program_unit_id'])
            ->where('academic_period_id', $row['resolved_leadership_academic_period_id'])
            ->whereNull('activity_id')
            ->whereNull('ends_at')
            ->exists();
    }

    private function normalizeExact(string $value): string
    {
        return Str::lower(trim($value));
    }

    private function normalizeLoose(string $value): string
    {
        return Str::lower(Str::ascii(trim($value)));
    }

    /**
     * Devuelve la fecha en formato Y-m-d, o null si $value no es una
     * fecha válida — mismo criterio de validación ('date') que el resto
     * del sistema (UserForm, LeadershipForm, DeliverableForm), aplicado
     * aquí a mano porque esta fila todavía no pasa por el Validator de
     * Laravel en bloque.
     */
    private function parseDate(string $value): ?string
    {
        if (Validator::make(['value' => $value], ['value' => ['date']])->fails()) {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d');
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

    private function matchEmploymentType(string $value): ?string
    {
        $needle = $this->normalizeLoose($value);

        foreach (EmploymentType::cases() as $case) {
            if ($this->normalizeLoose($case->label()) === $needle || $this->normalizeLoose($case->value) === $needle) {
                return $case->value;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  salida de validateRows()
     * @param  User  $actor  mismo actor de validateRows() — ver su docblock.
     * @return array{created: int, updated: int, skipped: int, rejected: int, rejected_rows: array<int, array>}
     */
    public function commit(array $rows, User $actor): array
    {
        $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0, 'rejected_rows' => [], 'warnings' => 0];

        foreach ($rows as $row) {
            if ($row['errors'] !== []) {
                $summary['rejected']++;
                $summary['rejected_rows'][] = $row;

                continue;
            }

            // Revalida contra el estado actual de la base de datos — no
            // contra la vista previa, que pudo quedar desactualizada.
            $this->resolveAction($row, $actor);

            if ($row['errors'] !== []) {
                $summary['rejected']++;
                $summary['rejected_rows'][] = $row;

                continue;
            }

            // Fase C: "avisa en el reporte" — se cuenta sin importar la
            // acción (Crear/Actualizar/Sin cambios), nunca bloquea nada.
            if ($row['warnings'] !== []) {
                $summary['warnings']++;
            }

            // Bug "al subir dos veces un archivo idéntico, la vista previa
            // dice «Sin cambios» pero el resumen final cuenta la cuenta
            // como «actualizada»": commitRow() nunca miraba esta acción ya
            // resuelta — escribía y contaba "actualizada" sin importar si
            // había algún cambio real. Una fila sin cambios no debe
            // tocar la base en absoluto, ni siquiera un UPDATE idéntico.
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

        // Columna opcional: ausente o vacía nunca borra un valor ya
        // guardado (ver comentario sobre employment_type_provided más
        // arriba) — solo se incluye en el UPDATE/CREATE cuando el archivo
        // sí traía un valor explícito para esta fila.
        if ($row['employment_type_provided']) {
            $attributes['employment_type'] = $row['resolved_employment_type'];
        }

        if ($row['employment_starts_at_provided']) {
            $attributes['employment_starts_at'] = $row['resolved_employment_starts_at'];
        }

        if ($row['employment_ends_at_provided']) {
            $attributes['employment_ends_at'] = $row['resolved_employment_ends_at'];
        }

        if ($row['existing_user_id']) {
            $user = User::findOrFail($row['existing_user_id']);
            $user->update($attributes);
            $action = 'update';
        } else {
            $attributes['password'] = Hash::make(Str::random(40));
            $user = User::create($attributes);
            $action = 'create';
        }

        // Fase C: "Es líder" = "Sí" garantiza el rol Líder sin importar lo
        // que traiga `roles` — ver resolveAction(), que ya anticipa este
        // mismo merge para que "Sin cambios" no quede mal resuelto.
        $roleNames = $row['wants_leadership']
            ? array_unique([...$row['resolved_role_names'], RoleName::Leader->value])
            : $row['resolved_role_names'];
        $roleIds = Role::whereIn('name', $roleNames)->pluck('id');
        $user->roles()->sync($roleIds);

        $this->ensureLeadership($user, $row);

        return $action;
    }

    /**
     * Idempotente: nunca duplica un liderazgo ya vigente para el mismo
     * docente+misional/proceso+periodo (mismo criterio que
     * leadershipAlreadySatisfied()). Siempre activity_id null y ends_at
     * null — un liderazgo creado por importación masiva es de alcance
     * amplio (todo el programa, nunca una actividad puntual) y abierto,
     * igual que LeadershipForm permite crear a mano.
     */
    private function ensureLeadership(User $user, array $row): void
    {
        if (! $row['wants_leadership']) {
            return;
        }

        if ($this->leadershipAlreadySatisfied($user, $row)) {
            return;
        }

        Leadership::create([
            'user_id' => $user->id,
            'activity_id' => null,
            'program_unit_id' => $row['resolved_leadership_program_unit_id'],
            'academic_period_id' => $row['resolved_leadership_academic_period_id'],
            'starts_at' => $row['resolved_leadership_starts_at'],
            'ends_at' => null,
        ]);
    }
}
