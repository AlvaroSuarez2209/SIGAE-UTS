# Diccionario de datos — SIGAE-UTS

Este documento describe el esquema de base de datos implementado en
PostgreSQL. Por convención del proyecto, **todo el esquema está en
inglés** (tablas, columnas, modelos Eloquent, enums) — el español queda
reservado para textos de interfaz y contenido cargado por el usuario
(ver `docs/manual-tecnico.md`, sección 5.9, "Estructura de carpetas
relevantes").

Convenciones: claves primarias `id` (bigint autoincremental), claves
foráneas `<entidad_singular>_id`, fechas con sufijo `_at` (datetime) o
`_date`/sin sufijo cuando son solo fecha civil (`start_date`,
`due_at` es datetime porque un entregable puede vencer a una hora
específica). Todas las tablas de dominio tienen `created_at`/`updated_at`
salvo `audit_logs` (de solo escritura por diseño, solo `created_at`).

Fuente de este documento: las 31 migraciones en `database/migrations/`
(contenido real al 2026-10-20) y los modelos Eloquent correspondientes en
`app/Models/`. Donde una columna tiene un cast a enum, se referencia el
enum (`app/Enums/`) en vez de listar sus valores a mano, para que este
documento no se desincronice si el enum cambia.

## Diagrama entidad-relación

```mermaid
erDiagram
    ROLE ||--o{ ROLE_USER : ""
    USER ||--o{ ROLE_USER : ""
    USER ||--o{ TEACHER_ASSIGNMENT : "docente"
    USER ||--o{ LEADERSHIP : "líder"
    USER ||--o{ EVIDENCE : "docente"
    USER ||--o{ DELIVERABLE_RECIPIENT : ""
    USER ||--o{ REVIEW : "revisor"
    USER ||--o{ AUDIT_LOG : "actor"
    USER }o--o| PROGRAM_UNIT : "adscripción (opcional)"
    USER ||--o{ INSTITUTION_SETTINGS : "updated_by (opcional)"

    ACADEMIC_PERIOD ||--o{ TEACHER_ASSIGNMENT : ""
    ACADEMIC_PERIOD ||--o{ LEADERSHIP : ""
    ACADEMIC_PERIOD ||--o{ DELIVERABLE : ""

    COMPONENT ||--o{ SUBCOMPONENT : ""
    COMPONENT ||--o{ ACTIVITY : ""
    SUBCOMPONENT ||--o{ ACTIVITY : "opcional"

    ACTIVITY ||--o{ TEACHER_ASSIGNMENT : ""
    ACTIVITY ||--o{ LEADERSHIP : "opcional"
    ACTIVITY ||--o{ DELIVERABLE : "opcional"

    PROGRAM_UNIT ||--o{ TEACHER_ASSIGNMENT : ""
    PROGRAM_UNIT ||--o{ LEADERSHIP : ""

    CROSS_CUTTING_COMMITMENT ||--o{ DELIVERABLE : "opcional"
    DELIVERABLE_TEMPLATE ||--o{ DELIVERABLE : "opcional (origen)"

    DELIVERABLE ||--o{ DELIVERABLE_RECIPIENT : ""
    DELIVERABLE ||--o{ EVIDENCE : ""
    DELIVERABLE ||--o{ DELIVERABLE_REFERENCE_FILE : ""

    EVIDENCE ||--o{ EVIDENCE_VERSION : ""
    EVIDENCE }o--|| EVIDENCE_VERSION : "current_version_id"
    EVIDENCE_VERSION ||--o{ EVIDENCE_FILE : ""
    EVIDENCE_VERSION ||--o{ EVIDENCE_LINK : ""
    EVIDENCE_VERSION ||--o{ REVIEW : ""

    REVIEW ||--o{ OBSERVATION : ""
```

## Catálogo de tablas

### `users`

Cuentas de acceso de todo el personal (docentes, líderes, coordinación,
administradores, auditores) y su referencia institucional.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Nombre completo |
| `document_number` | string | sí | `null` | Único; cédula u otro identificador institucional |
| `document_type` | string | sí | `null` | **Agregada 2026-10-05.** Código crudo (`CC`, `CE`, `TI`, `PA` — los mismos 4 que acepta la importación masiva, ver `App\Services\TeacherImport\TeacherImportService::DOCUMENT_TYPES`). Deliberadamente **sin** cast a `App\Enums\DocumentType` (ese enum es solo la etiqueta legible, reutilizada en `UserForm`/"Mi perfil"/`AuditLogPresenter`): un cast a enum rompería la comparación cruda que hace `TeacherImportService::resolveAction()` contra el valor del archivo importado |
| `program_unit_id` | bigint | sí | `null` | **Agregada 2026-10-05.** FK a `program_units`, `nullOnDelete`. Programa de adscripción informativo del docente/líder — independiente de `teacher_assignments`/`leaderships` reales; cambiarlo solo afecta los filtros de Coordinación e Informes |
| `employment_type` | string | sí | `null` | **Agregada 2026-11-06, valores renombrados 2026-12-08 (segunda revisión de la directora, punto 5).** Uno de los 5 valores de `App\Enums\EmploymentType`: `planta`, `tiempo_completo_11m`, `medio_tiempo_11m`, `tiempo_completo_4m`, `medio_tiempo_4m` — nunca obligatorio, "Sin definir" cuando es `null`. Sin cast a enum, mismo criterio que `document_type` (ver arriba). Usado por `AssignmentForm` para validar el tope semanal de horas (ver `employment_type_hour_limits`) |
| `employment_starts_at` | date | sí | `null` | **Agregada 2026-12-08 (segunda revisión de la directora, punto 5, fase B).** Fecha de inicio de la vinculación — editable para cualquier tipo, pero obligatoria (junto con `employment_ends_at`, fin ≥ inicio) solo para los tipos de 4 meses. Usada por `User::isEligibleRecipientOf()` para decidir si un docente 4M recibe un entregable cuyo rango `opens_at..due_at` se cruce con esta vinculación |
| `employment_ends_at` | date | sí | `null` | **Agregada 2026-12-08 (segunda revisión de la directora, punto 5, fase B).** Fecha de fin de la vinculación — ver `employment_starts_at` |
| `email` | string | no | — | Único; usado para login |
| `email_verified_at` | timestamp | sí | `null` | No usado activamente (no hay verificación de correo en el MVP) |
| `password` | string | no | — | Hash bcrypt (cast `hashed` de Laravel) |
| `is_active` | boolean | no | `true` | Cuenta desactivada no puede iniciar sesión, pero conserva todo su histórico |
| `remember_token` | string | sí | `null` | Para "recordarme" |
| `created_at`, `updated_at` | timestamp | — | — | |

**Relaciones**: `roles` (N:N vía `role_user`), `programUnit` (N:1), `teacherAssignments`/`leaderships`/`evidences` (1:N, como docente/líder según el rol), `institutionSettings.updatedBy` (1:N inverso, opcional).

### `roles`

Catálogo fijo de roles del sistema (sembrado por `RoleSeeder`, no
editable desde la interfaz).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Único; slug en inglés: `administrator`, `coordination`, `leader`, `teacher`, `auditor` (`App\Enums\RoleName`) |
| `label` | string | no | — | Etiqueta en español para mostrar en la interfaz (ej. "Administrador") |
| `created_at`, `updated_at` | timestamp | — | — | |

### `role_user` (pivote)

Relación N:N entre `users` y `roles` — un usuario puede tener varios
roles simultáneamente (ej. un líder que también es docente).

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `user_id` | bigint | no | FK `users`, `cascadeOnDelete` |
| `role_id` | bigint | no | FK `roles`, `cascadeOnDelete` |
| `created_at`, `updated_at` | timestamp | — | |

Única `(user_id, role_id)`.

### `program_units`

Programa académico o unidad donde aplica una asignación (catálogo
parametrizable).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Único |
| `is_active` | boolean | no | `true` | Se desactiva, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

### `components`

Docencia, Investigación, Extensión, Otras actividades, u otros que se
configuren (catálogo parametrizable).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Único |
| `is_active` | boolean | no | `true` | Se desactiva, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

### `subcomponents`

Subcategoría dentro de un componente (ej. Procesos OACA, Procesos ODA,
Comités, Otras).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `component_id` | bigint | no | — | FK a `components`, `restrictOnDelete` |
| `name` | string | no | — | Único junto con `component_id` |
| `is_active` | boolean | no | `true` | Se desactiva, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

### `activities`

Actividad concreta del catálogo, siempre ligada a un componente y
opcionalmente a un subcomponente.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `component_id` | bigint | no | — | FK a `components`, `restrictOnDelete` |
| `subcomponent_id` | bigint | sí | `null` | FK a `subcomponents`, `nullOnDelete` |
| `name` | string | no | — | Ver restricción de unicidad abajo |
| `is_active` | boolean | no | `true` | Se desactiva, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

**Restricciones de unicidad** (agregadas 2026-09-25, respaldo a nivel de
BD contra duplicados exactos; la protección real insensible a
mayúsculas/tildes la hace `App\Rules\CaseAccentInsensitiveUnique` en el
formulario):
- `UNIQUE(component_id, subcomponent_id, name)` para cuando sí hay subcomponente.
- Índice único parcial `activities_component_name_unique_no_subcomponent` sobre `(component_id, name) WHERE subcomponent_id IS NULL` — necesario porque Postgres trata cada `NULL` como distinto en un índice único normal.

### `academic_periods`

Periodo académico y su estado.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Único. Ej. "2026-1" |
| `status` | string | no | `'planning'` | Enum `App\Enums\AcademicPeriodStatus`: `planning`, `active`, `closed`, `archived` |
| `start_date`, `end_date` | date | no | — | Solo editables mientras `status = planning` |
| `created_at`, `updated_at` | timestamp | — | — | |

Transiciones válidas: `planning → active → closed → archived`, y
excepcionalmente `closed → active` (reapertura, auditada — ver
`audit_logs`).

### `teacher_assignments`

Asignación de una actividad a un docente dentro de un periodo, con sus
horas. **Las horas no determinan avance ni cantidad de entregables** —
eso sigue siendo puramente informativo — pero sí se usan, desde la
segunda revisión de la directora (punto 5), para validar el tope
semanal de horas por tipo de vinculación del docente (ver
`employment_type_hour_limits` y `App\Services\Distribution\HourBudget`).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `user_id` | bigint | no | — | FK `users` (docente), `cascadeOnDelete` |
| `academic_period_id` | bigint | no | — | FK, `restrictOnDelete` |
| `activity_id` | bigint | no | — | FK, `restrictOnDelete` |
| `program_unit_id` | bigint | no | — | FK, `restrictOnDelete` |
| `assigned_hours` | decimal(5,2) | no | — | **Horas académicas de 45 min** (no horas de 60 min) desde el punto 5. **Admite decimales desde el prompt 1 de horas con decimales** (de 0,01 a 99,99, hasta 2 decimales exactos — el cast `decimal:2` del modelo siempre la da como string, nunca como float, para no perder precisión) |
| `notes` | text | sí | `null` | |
| `created_at`, `updated_at` | timestamp | — | — | |

Única `(user_id, academic_period_id, activity_id, program_unit_id)` —
evita duplicados exactos, pero permite que un docente tenga varias
actividades y que una actividad tenga varios docentes.

**Índice de rendimiento** (agregado 2026-09-25): `(academic_period_id,
program_unit_id, activity_id)` — usado por `Dashboard::leaderPanel()`,
que filtra por estas 3 columnas sin tocar `user_id`.

### `employment_type_hour_limits`

**Agregada 2026-11-06, ampliada 2026-12-08 (segunda revisión de la
directora, punto 5).** Conjunto FIJO de 5 filas (una por cada
`App\Enums\EmploymentType`) — la pantalla "Topes de horas" solo edita,
nunca crea ni borra ninguna.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `employment_type` | string | no | — | Único; uno de los 5 valores de `App\Enums\EmploymentType` |
| `weekly_hour_limit` | unsigned int | no | — | Tope semanal en horas de 60 min (40 para Planta/Tiempo completo 11M/Tiempo completo 4M; 20 para Medio tiempo 11M/Medio tiempo 4M) — `App\Services\Distribution\HourBudget::weeklyLimitCentiminutes()` lo convierte a centiminutos (minutos × 100, entero, sin floats) para compararlo contra las horas académicas (45 min) de `teacher_assignments.assigned_hours`, también en centiminutos exactos |
| `vigencia` | string | sí | `null` | **Reemplaza a `duration_months` (quitada 2026-12-08).** Texto libre con la vigencia de cada tipo tal como la describió la directora (ej. "De febrero a diciembre", "4 meses por semestre, según fechas") — puramente descriptivo, nunca se usa para validar fechas |
| `created_at`, `updated_at` | timestamp | — | — | |

### `teacher_period_extra_minutes`

**Agregada 2026-12-08 (segunda revisión de la directora, punto 5).** La
fracción adicional (15 o 30 minutos) que Coordinación fija sobre el
total semanal de horas de un docente en un periodo — al final de la
distribución semanal, independiente de cada `teacher_assignment`
individual. Sin fila para un docente+periodo equivale a 0 minutos
extra. **Desde el prompt 1 de horas con decimales ya no se fija una
sola vez**: se puede editar o dejar en "Sin fracción" (fila con
`extra_minutes = 0`, nunca se borra la fila) mientras el periodo no
esté cerrado, siempre con la misma validación del tope semanal que una
asignación nueva.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `user_id` | bigint | no | — | FK `users` (docente), `cascadeOnDelete` |
| `academic_period_id` | bigint | no | — | FK, `cascadeOnDelete` |
| `extra_minutes` | unsigned smallint | no | — | Uno de `[0, 15, 30]` (0,33 = 15 min, 0,66 = 30 min) — validado en PHP (`App\Livewire\Distribution\AssignmentForm::saveExtraMinutes()`), sin `CHECK` en la base de datos |
| `created_at`, `updated_at` | timestamp | — | — | |

Única `(user_id, academic_period_id)` — una sola fila por
docente+periodo; `updateOrCreate()` la actualiza en vez de duplicarla
cuando la fracción cambia o se quita.

### `leaderships`

Uno o varios líderes por ámbito (programa completo o una actividad
puntual) y periodo, con vigencia temporal.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `user_id` | bigint | no | — | FK `users` (líder), `cascadeOnDelete` |
| `activity_id` | bigint | sí | `null` | FK, `nullOnDelete`. Si es nulo, el ámbito es todo el `program_unit_id` |
| `program_unit_id` | bigint | no | — | FK, `restrictOnDelete` |
| `academic_period_id` | bigint | no | — | FK, `restrictOnDelete` |
| `starts_at`, `ends_at` | date | `ends_at` sí | `ends_at` → `null` | `ends_at` nulo = vigente. Se "finaliza" fijando `ends_at`, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

`User::canLeadAssignment()` resuelve si un líder puede ver/revisar una
`teacher_assignment` concreta a partir de estas columnas + la fecha
actual.

**Agregada 2026-12-09 (segunda revisión de la directora, punto 5, fase
C):** además de `LeadershipForm` (creación manual, un registro a la
vez), ahora también `App\Services\TeacherImport\TeacherImportService`
puede crear filas aquí desde la plantilla de Coordinación (columna
«¿Es líder?» en «Sí» + misional/proceso + periodo + fecha desde) —
siempre con `activity_id` y `ends_at` en `null` (alcance amplio,
vigente), nunca duplicando una fila ya vigente para el mismo
docente+misional/proceso+periodo.

**Agregada 2026-12-09 (segunda revisión de la directora, punto 5, fase
D):** `LeadershipIndex::confirmReplace()` agrega una tercera forma de
escribir aquí — "Reemplazar/Designar líder", mientras el periodo esté
en planeación o activo: en una sola transacción, fija `ends_at` (día
anterior a la fecha efectiva) del liderazgo abierto del mismo ámbito
si existe, y crea una fila nueva con `starts_at` = fecha efectiva y
`ends_at` nulo. No hay columna para el motivo del reemplazo — vive
solo en `audit_logs.metadata` (acción `leadership_replaced`), nunca en
esta tabla.

**Índice de rendimiento** (agregado 2026-09-25): `(user_id,
academic_period_id, program_unit_id)` — usado por
`User::leaderships()->where('academic_period_id', ...)` y por el `JOIN`
de `Evidence::scopeReviewableBy()`.

### `cross_cutting_commitments`

Clasificación para entregables que no dependen de una actividad de la
distribución (catálogo parametrizable).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | Único |
| `is_active` | boolean | no | `true` | Se desactiva, nunca se borra |
| `created_at`, `updated_at` | timestamp | — | — | |

### `deliverable_templates`

Configuración reutilizable de un entregable (no tiene fechas propias;
sirve para prellenar entregables concretos).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `name` | string | no | — | **Único desde 2026-10-05** (respaldo a nivel de BD; la protección real insensible a mayúsculas/tildes la hace `CaseAccentInsensitiveUnique` en `TemplateForm::save()`) |
| `description`, `instructions`, `completion_criteria` | text | sí | `null` | |
| `is_mandatory` | boolean | no | `true` | |
| `is_intersemester` | boolean | no | `false` | **Agregada 2026-12-08 (segunda revisión de la directora, punto 5, fase B).** Valor por defecto para "Entrega del intersemestral" (ver la misma columna en `deliverables`), copiado al entregable al elegir esta plantilla — nunca leído para nada más |
| `periodicity_type` | string | no | — | Enum `App\Enums\PeriodicityType`: `single`, `by_term`, `monthly`, `biweekly`, `weekly`, `by_milestone`, `extraordinary` |
| `allowed_evidence_types` | json | no | — | Array de `App\Enums\EvidenceType`: `file`, `text`, `link` (ver nota de migración de fusión más abajo) |
| `allowed_file_types` | json | sí | `null` | Array de extensiones, ej. `["pdf","docx"]` |
| `max_files` | unsigned int | no | `1` | |
| `max_file_size_mb` | unsigned int | no | `10` | |
| `weight_percentage` | unsigned tinyint | sí | `null` | 1–100 |
| `is_active` | boolean | no | `true` | |
| `created_by` | bigint | sí | `null` | **Agregada 2026-12-15 (ajuste de permisos: líder en Entregables/Plantillas).** FK a `users`, `nullOnDelete`. Sin backfill: toda plantilla creada antes de esta columna quedó en `null` — edición exclusiva de Administrador/Coordinación (ver `DeliverableTemplatePolicy::update()`). Se fija solo al crear (nunca al editar); una plantilla no está ligada a programa ni actividad, así que un Líder puede **ver** todas pero solo **editar** las que él mismo creó |
| `created_at`, `updated_at` | timestamp | — | — | |

### `deliverables`

La obligación concreta: fechas, reglas y ámbito. Copia (no referencia
en vivo) los valores de la plantilla al crearse, para que un cambio
posterior en la plantilla no altere retroactivamente entregables ya
creados.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `deliverable_template_id` | bigint | sí | `null` | FK, `nullOnDelete`. Solo trazabilidad de origen |
| `status` | string | no | `'published'` | **Agregada 2026-10-05.** Enum `App\Enums\DeliverableStatus`: `draft`, `published`. Default `'published'` para que todo entregable ya existente antes de esta columna quedara igual que antes (visible, con destinatarios/evidencia ya sincronizados). Un Borrador nunca es visible para los docentes ni genera evidencia |
| `academic_period_id` | bigint | no | — | FK, `restrictOnDelete` |
| `activity_id` | bigint | sí | `null` | FK, `restrictOnDelete`. Mutuamente excluyente con `cross_cutting_commitment_id` |
| `cross_cutting_commitment_id` | bigint | sí | `null` | FK, `restrictOnDelete`. Mutuamente excluyente con `activity_id` |
| `name` | string | no | — | |
| `description`, `instructions`, `completion_criteria` | text | sí | `null` | |
| `is_mandatory` | boolean | no | `true` | Solo los obligatorios afectan el % de avance |
| `is_intersemester` | boolean | no | `false` | **Agregada 2026-12-08 (segunda revisión de la directora, punto 5, fase B).** "Entrega del intersemestral" — solo puede llegar a docentes de 11 meses (`planta`, `tiempo_completo_11m`, `medio_tiempo_11m`); un docente 4M nunca se le asigna, sin importar sus fechas de vinculación (ver `User::isEligibleRecipientOf()`, usado por `DeliverableForm::candidateTeachers()`, `TeacherAssignmentObserver` y el comando `deliverables:sync-recipients`) |
| `periodicity_type` | string | no | — | Ver enum arriba |
| `opens_at`, `due_at` | datetime | no | — | Además de delimitar el entregable, acotan — junto con `is_intersemester` — qué docentes 4M son elegibles como destinatarios: solo quienes tengan `employment_starts_at..employment_ends_at` cruzado con este rango (sin fechas definidas, se consideran elegibles hasta que se definan) |
| `closes_at` | datetime | sí | `null` | **Reinterpretada 2026-12-10 (APP-07, revisión de la directora).** El único corte real de envío: `due_at` solo identifica el atraso (dispara el estado `expired` vía `evidences:mark-overdue`, nunca bloquea nada), `closes_at` es lo que de verdad impide editar/enviar una vez pasado — junto con el estado del periodo (ver `Deliverable::acceptsEvidenceSubmissions()`/`isPastClosingDate()`). Sin valor, nunca bloquea por fecha |
| `allowed_evidence_types` | json | no | — | Ver enum `EvidenceType` arriba |
| `allowed_file_types` | json | sí | `null` | |
| `max_files` | unsigned int | no | `1` | |
| `max_file_size_mb` | unsigned int | no | `10` | |
| `weight_percentage` | unsigned tinyint | sí | `null` | |
| `created_by` | bigint | sí | `null` | **Agregada 2026-12-17 (ajuste de permisos: líder en Entregables/Plantillas, punto 1).** FK a `users`, `nullOnDelete`. Sin backfill: todo entregable creado antes de esta columna quedó en `null` — edición/eliminación exclusiva de Administrador/Coordinación (ver `DeliverablePolicy`). Se fija solo al crear (nunca al editar, ver `DeliverableForm::normalizeData()`); un Líder solo puede **editar/eliminar/gestionar** los entregables que él mismo creó dentro de su ámbito vigente, pero sigue **viendo** los de otros líderes/Coordinación/Administrador en su mismo ámbito |
| `created_at`, `updated_at` | timestamp | — | — | |

**Restricción a nivel de base de datos** (`CHECK`, no solo validación de
aplicación):

```sql
ALTER TABLE deliverables ADD CONSTRAINT deliverables_exactly_one_scope
CHECK ((activity_id IS NOT NULL)::int + (cross_cutting_commitment_id IS NOT NULL)::int = 1)
```

**Índice de rendimiento** (agregado 2026-09-25): `academic_period_id` —
filtro repetido en casi toda la app (Dashboard, `DeliverableForm`,
`AssignmentForm`, `LeadershipForm`...).

**Migración de fusión de tipos de evidencia (2026-10-05, irreversible):**
el valor `multiple_files` de `allowed_evidence_types` se fusionó con
`file` (ver `App\Enums\EvidenceType`, que ya no tiene un caso
`MultipleFiles` — `max_files` siempre fue el único campo real que
controla la cantidad). Cualquier fila sembrada antes de esa fecha con
`"multiple_files"` en su JSON fue reescrita a `"file"`; no es posible
distinguir retroactivamente cuáles filas tenían originalmente cuál valor.

### `deliverable_recipients` (pivote)

Docente(s) destinatario(s) de un entregable concreto.

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `deliverable_id` | bigint | no | FK, `cascadeOnDelete` |
| `user_id` | bigint | no | FK, `cascadeOnDelete` |
| `created_at`, `updated_at` | timestamp | — | |

Única `(deliverable_id, user_id)`.

Al guardar destinatarios se crea automáticamente una `evidence` en
estado `pending` para cada uno (`Deliverable::ensureEvidencesForRecipients()`);
si alguien deja de ser destinatario, su evidencia ya creada **no se
borra**.

### `deliverable_reference_files`

**Tabla nueva (RF-038).** Archivo(s) de referencia (plantilla,
instructivo o formato) que Administración/Coordinación puede adjuntar a
un entregable, además del texto libre de `instructions`. Mismo patrón
que `evidence_files`.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `deliverable_id` | bigint | no | — | FK, `cascadeOnDelete` |
| `original_name` | string | no | — | Nombre visible para el usuario |
| `stored_name` | string | no | — | Único. Nombre real en disco — generado aleatoriamente por Laravel (`UploadedFile::store()`), nunca predecible ni igual al nombre original |
| `disk_path` | string | no | — | Ruta relativa dentro del disco `local` (privado, `storage/app/private`, sin URL pública — ver `config/filesystems.php`) |
| `mime_type` | string | no | — | Detectado del archivo real |
| `size_bytes` | unsigned bigint | no | — | |
| `is_active` | boolean | no | `true` | "Quitar" nunca borra la fila ni el archivo físico — solo pone esto en `false` (`Deliverable::removeReferenceFile()`), mismo principio que los catálogos |
| `uploaded_by` | bigint | sí | `null` | FK `users`, `nullOnDelete` |
| `created_at`, `updated_at` | timestamp | — | — | |

**Límites** (fijos, no configurables por entregable — a diferencia de
`evidences`): máximo `DeliverableReferenceFile::MAX_FILES` = 3 archivos,
`DeliverableReferenceFile::MAX_FILE_SIZE_MB` = 10 MB c/u, mismas
extensiones por defecto que el resto del proyecto
(`Deliverable::DEFAULT_ALLOWED_FILE_TYPES`: pdf, doc, docx, jpg, jpeg,
png).

**Descarga**: sin URL pública — pasa siempre por
`DeliverableReferenceFileDownloadController`, que verifica permisos en
cada solicitud vía `DeliverableReferenceFilePolicy`
(`Deliverable::isReferenceFileViewableBy()`): Administrador/Coordinación/
Auditor siempre; el docente si es destinatario del entregable; el líder
si puede revisar al menos una evidencia de ese entregable dentro de su
ámbito vigente (mismo criterio que `Evidence::isReviewableBy()`). Un
archivo desactivado nunca se puede descargar, sin importar el rol.

**Auditoría**: adjuntar y quitar quedan en `audit_logs` contra el propio
`Deliverable` (acciones `deliverable_reference_file_attached`/
`deliverable_reference_file_removed`, con el nombre del archivo en el
detalle) — no existe una acción de "reemplazar": en la interfaz es quitar
uno + adjuntar otro, cada uno ya auditado por separado.

### `evidences`

Registro presentado por el docente para un entregable — el "expediente"
que agrupa todas sus versiones.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `deliverable_id` | bigint | no | — | FK, `cascadeOnDelete` |
| `user_id` | bigint | no | — | FK (docente), `cascadeOnDelete` |
| `status` | string | no | `'pending'` | Enum `App\Enums\EvidenceStatus`: `pending`, `draft`, `submitted`, `needs_adjustment`, `approved`, `expired`, `exempt`. **`expired` sigue siendo editable** (APP-07, 2026-12-10): mientras no se haya pasado `deliverables.closes_at` y el periodo esté Activo, el docente puede seguir guardando borrador y enviar — `Evidence::startOrGetDraftVersion()` la deja en `expired` en vez de saltar a `draft` mientras edita, para que `evidences:mark-overdue` (que solo consulta `pending`/`draft`) nunca la vuelva a tocar |
| `exemption_reason` | text | sí | `null` | **Agregada 2026-10-04.** Motivo que el propio docente (o Administrador/Coordinación) debe explicar al marcar la evidencia como `exempt` (ver `Evidence::markExempt()`/`removeExemption()`). Antes de esta columna, ese motivo solo vivía en `audit_logs.metadata->justification` (un registro de solo lectura, nunca mostrado a nadie); esta migración hizo un *backfill* desde ahí para las evidencias que ya estaban exentas al momento de aplicarla |
| `current_version_id` | bigint | sí | `null` | FK a `evidence_versions`, `nullOnDelete`. Agregada en una migración posterior por dependencia circular con `evidence_versions` |
| `created_at`, `updated_at` | timestamp | — | — | |

Única `(deliverable_id, user_id)` — un docente tiene como máximo un
expediente de evidencia por entregable (el histórico vive en
`evidence_versions`, no en filas duplicadas de `evidences`).

**Índices de rendimiento** (agregados 2026-09-25): `status` y `user_id`
por separado (el `UNIQUE(deliverable_id, user_id)` existente solo cubre
`user_id` como segunda columna, no como filtro independiente) —
usados por `ReviewInbox`, `Dashboard` (`leaderPanel`/`coordinationPanel`),
`UserForm` y `User::evidences()`.

### `evidence_versions`

Cada ajuste o reenvío genera una versión nueva; ninguna versión anterior
se modifica ni se borra.

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `evidence_id` | bigint | no | FK, `cascadeOnDelete` |
| `version_number` | unsigned int | no | Único junto con `evidence_id` |
| `description` | text | sí | Notas del docente; también es el contenido cuando el tipo de evidencia incluye "texto" |
| `submitted_at` | datetime | sí | Nulo mientras es borrador; al fijarse, la versión queda protegida contra edición |
| `created_by` | bigint | no | FK `users`, `restrictOnDelete` |
| `created_at`, `updated_at` | timestamp | — | |

### `evidence_files`

Archivo adjunto a una versión de evidencia.

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `evidence_version_id` | bigint | no | FK, `cascadeOnDelete` |
| `original_name` | string | no | Nombre visible para el usuario |
| `stored_name` | string | no | Único. Nombre real en disco — generado aleatoriamente por Laravel (`Illuminate\Http\UploadedFile::store()`), nunca predecible ni igual al nombre original |
| `disk_path` | string | no | Ruta relativa dentro del disco `local` (privado, `storage/app/private`, sin URL pública — ver `config/filesystems.php`) |
| `mime_type` | string | no | Detectado del archivo real, no solo por extensión |
| `size_bytes` | unsigned bigint | no | |
| `created_at`, `updated_at` | timestamp | — | |

### `evidence_links`

Enlace registrado como soporte.

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `evidence_version_id` | bigint | no | FK, `cascadeOnDelete` |
| `url` | string | no | |
| `label` | string | sí | |
| `created_at`, `updated_at` | timestamp | — | |

### `reviews`

Decisión de un líder/coordinación/administrador sobre una versión de
evidencia concreta.

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `evidence_version_id` | bigint | no | FK, `cascadeOnDelete` |
| `reviewer_id` | bigint | no | FK `users`, `restrictOnDelete` |
| `decision` | string | no | Enum `App\Enums\ReviewDecision`: `approved`, `returned` |
| `decided_at` | datetime | no | |
| `created_at`, `updated_at` | timestamp | — | |

### `observations`

Comentario asociado a una revisión (obligatorio si la decisión es
`returned`).

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `id` | bigint | no | PK |
| `review_id` | bigint | no | FK, `cascadeOnDelete` |
| `body` | text | no | |
| `created_at`, `updated_at` | timestamp | — | |

### `institution_settings`

**Tabla nueva (2026-10-05).** Fila única (singleton) con el nombre y los
logos institucionales configurables desde Administración, en vez de
hardcodeados — ver `App\Models\InstitutionSettings`. Se decidió
deliberadamente **no** generalizarla a una tabla `system_parameters`
tipo llave-valor (ver "Desviaciones" abajo): sigue sin existir un segundo
parámetro global que justifique esa generalización.

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | `1` (forzado) | PK. `CHECK(id = 1)` a nivel de base de datos — singleton garantizado, no solo por convención de aplicación |
| `name` | string | no | — | Sembrado inicialmente con "Institución Universitaria Tecnológica de Santander" |
| `logo_login_path` | string | sí | `null` | Ruta dentro del disco `institution` (público). `null` = usar el logo estático de `public/images/logo/` — nunca una ruta vacía que haya que interpretar. Logo apaisado, solo para `guest.blade.php` (pantalla de login) |
| `logo_mark_path` | string | sí | `null` | Mismo criterio que arriba. Logo cuadrado, usado en el sidebar, el PDF de informes (`ReportTheme::logoPath()`) y las plantillas de correo |
| `updated_by` | bigint | sí | `null` | FK `users`, `nullOnDelete` |
| `created_at`, `updated_at` | timestamp | — | — | |

### `audit_logs`

Bitácora de acciones críticas. **Sin `updated_at`** — es un registro de
solo escritura desde el punto de vista de la aplicación (no existe
ninguna ruta que permita editarlo o borrarlo).

| Columna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | bigint | no | autoincremental | PK |
| `user_id` | bigint | sí | `null` | FK `users`, `nullOnDelete`. Actor; nulo en intentos de login fallidos y en acciones del scheduler (ej. `evidences:mark-overdue`) |
| `action` | string | no | — | Ej. `login`, `login_failed`, `login_blocked_inactive`, `logout`, `created`, `updated`, `evidence_marked_exempt`, `evidence_exemption_removed`, `evidence_marked_overdue` |
| `auditable_type`, `auditable_id` | morph | sí | `null` | Referencia polimórfica al registro afectado |
| `metadata` | json | sí | `null` | Valor nuevo (`changes`), valor anterior (`previous`) y campos redactados (`redacted_fields`) — nunca contiene contraseñas |
| `ip_address` | string(45) | sí | `null` | Ver `docs/manual-tecnico.md` §5.16 — base legal y a quién se le permite consultarla |
| `created_at` | datetime | no | — | Único timestamp de la tabla |

**Índices de rendimiento** (agregados 2026-09-21): `created_at`,
`user_id` y `action` por separado — `AuditLogIndex` siempre ordena por
`created_at` DESC y opcionalmente filtra por los otros dos, y
`foreignId()->constrained()` **no** crea un índice en PostgreSQL por sí
solo (a diferencia de MySQL/InnoDB).

**`action`, `auditable_type` y las claves de `metadata->changes`/`metadata->previous` se
guardan siempre en inglés/snake_case, a propósito** — es nomenclatura de
código (y de qué se filtra en el `WHERE`), no texto para mostrar. La
traducción a español para la pantalla de Auditoría
(`admin/audit-logs`) vive en un único lugar,
`App\Services\Audit\AuditLogPresenter`, que la tabla y el filtro
"Acción" reutilizan por igual — nunca se traduce el valor almacenado.
Ver `docs/manual-tecnico.md` §5.12 para el detalle completo (qué pasa
con un valor sin traducción mapeada, por qué "Cuenta desactivada" solo
aplica a `User` y no a los demás catálogos, campos redactados, etc.).

## Tablas de infraestructura de Laravel (no son parte del modelo de dominio)

`cache`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`,
`sessions` — generadas por el framework para cachés, colas, la sesión
con `SESSION_DRIVER=database`, etc. No requieren diccionario propio.

No existe una tabla `notifications`: las 14 clases de notificación del
sistema (`app/Notifications/`) usan únicamente el canal `mail` de
Laravel (`via(): ['mail']`), nunca el canal `database` — por eso no hay
ninguna fila de notificación persistida, solo el *job* en cola
(`jobs`, mientras se procesa) y el correo ya enviado.

## Desviaciones respecto al modelo conceptual original

Dos de las tres tablas mencionadas en la especificación inicial que no
se implementaron siguen sin existir, pero la **funcionalidad** que una de
ellas representaba sí se construyó después por otro camino — se
corrige esa nota frente a la versión anterior de este documento:

- **`system_parameters`**: sigue sin existir. No se necesitó ninguna
  configuración global tipo llave-valor — todo lo "parametrizable" del
  sistema (componentes, subcomponentes, actividades, programas,
  compromisos transversales, plantillas de entregables, y desde
  2026-10-05 también la identidad institucional vía `institution_settings`)
  terminó siendo un catálogo propio con su propia tabla y pantalla de
  administración, más explícito y seguro (con sus propias validaciones)
  que un almacén genérico.
- **`imports`**: sigue sin existir una tabla propia para auditar
  importaciones. **Corrección:** la funcionalidad sí se construyó
  (2026-10-05, `App\Services\TeacherImport\TeacherImportService`,
  Administración → Usuarios → Importar docentes) — una plantilla Excel,
  validación fila por fila con vista previa, y un resumen de
  creados/actualizados/omitidos/rechazados. Pero es para **cuentas de
  usuario** (docentes/líderes), no para la "distribución docente" que la
  especificación original tenía en mente; y no deja una fila de
  auditoría dedicada por archivo importado, solo la entrada genérica
  `created`/`updated` de `audit_logs` por cada fila procesada (vía el
  trait `Auditable` de `User`, y desde 2026-12-09 también de
  `Leadership` cuando la fila crea un liderazgo).
- **`notifications`**: sigue sin existir esa tabla (ver nota en la
  sección anterior). **Corrección:** la nota anterior de este documento
  decía que "no se implementó un sistema de notificaciones push/email" —
  eso ya no es cierto. Desde 2026-09-23 el sistema envía 14 notificaciones
  reales por correo (asignación de entregable, envío, aprobación,
  devolución, vencimiento, exención y su reverso, asignación de
  liderazgo, restablecimiento de contraseña), todas vía el canal `mail`
  encolado (`ShouldQueue`, `QUEUE_CONNECTION=database`) — simplemente no
  usan el canal `database` de notificaciones de Laravel, así que no
  generan una fila en una tabla `notifications` (que de todos modos
  nunca existió).

## Qué se agregó o corrigió frente a la versión anterior de este documento

- **Tabla nueva**: `institution_settings`.
- **Columnas nuevas**: `users.document_type`, `users.program_unit_id`,
  `deliverables.status`, `evidences.exemption_reason`.
- **Restricciones nuevas documentadas**: unicidad de `activities.name`
  (compuesta + índice parcial), unicidad de `deliverable_templates.name`,
  `CHECK(id = 1)` de `institution_settings`.
- **Índices de rendimiento documentados** (ninguno estaba en la versión
  anterior): `audit_logs` (`created_at`, `user_id`, `action`),
  `evidences` (`status`, `user_id`), `deliverables.academic_period_id`,
  `teacher_assignments` y `leaderships` (compuestos).
- **Enum `EvidenceType` corregido**: ya no incluye `multiple_files`
  (fusionado con `file` en 2026-10-05); se documenta la migración de
  fusión y su irreversibilidad.
- **Sección "Desviaciones" corregida**: las notas sobre `imports` y
  `notifications` afirmaban que esas funcionalidades no existían — ya
  no es cierto para ninguna de las dos (ver arriba); se mantiene la nota
  solo sobre la ausencia de las *tablas* `imports`/`notifications` en sí.
- **Nuevo**: nota explícita de que no existe tabla `notifications`
  porque el sistema solo usa el canal `mail`.
- **Diagrama entidad-relación**: se agregó `INSTITUTION_SETTINGS` y su
  relación opcional con `USER` (`updated_by`), y la relación opcional
  `USER`→`PROGRAM_UNIT` (adscripción).
- **Formato**: se agregaron columnas explícitas de Nulo/Default en las
  tablas que antes solo tenían "Notas", para que esa información no
  dependiera de inferirla del código.
- **`leaderships` (2026-12-09)**: se documenta que la importación
  masiva de docentes ahora también puede crear filas aquí (antes solo
  `LeadershipForm`), y que "Reemplazar/Designar líder"
  (`LeadershipIndex::confirmReplace()`) es una tercera forma de
  escribir aquí, con su propia acción de auditoría
  (`leadership_replaced`).
