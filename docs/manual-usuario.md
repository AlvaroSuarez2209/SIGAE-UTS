# Manual de usuario — SIGAE-UTS

SIGAE-UTS organiza lo que cada persona ve y puede hacer según su(s)
**rol(es)**. Una misma cuenta puede tener varios roles a la vez (por
ejemplo, un líder que también es docente ve ambos paneles).

Para entrar al sistema, abre la aplicación en el navegador e ingresa tu
correo institucional y contraseña en la pantalla de inicio de sesión.
Si tu cuenta fue desactivada por un administrador, el sistema te lo
indicará y no podrás continuar, aunque la contraseña sea correcta.

**"Mi perfil"** (enlace en la parte inferior del menú lateral, junto a
"Cerrar sesión") está disponible para cualquier persona autenticada,
sin importar su rol: permite actualizar tu nombre, y por separado — con
su propio botón "Guardar" — cambiar tu contraseña pidiendo primero la
actual. El número y tipo de documento, el correo y el programa de
adscripción se muestran de solo lectura (fondo gris, no editables): si
necesitas corregir alguno, debe hacerlo un Administrador desde
"Usuarios". Tampoco incluye tus roles ni el estado de tu cuenta
(activa/inactiva): eso también es exclusivo de un Administrador.

**Orden de configuración inicial** (ajuste del 15 de diciembre): en el
menú lateral, Administrador y Coordinación ven una insignia numerada
junto a cada pantalla de catálogos y gestión (Programas, Componentes,
Subcomponentes, Actividades, Compromisos transversales, Usuarios,
Periodos, Asignaciones, Liderazgos, Plantillas de entregables y
Entregables) que indica el orden recomendado para configurar el sistema
por primera vez, según lo que cada pantalla necesita que ya exista
(por ejemplo, Subcomponentes necesita que haya al menos un Componente).
La numeración se lee de arriba hacia abajo en el menú (1, 2, 3...): las
secciones Catálogos, Administración y Gestión académica están en ese
orden exacto para que así sea. Las pantallas de uso diario (Mi panel,
Mis entregables, Revisión, Reportes), la Vista jerárquica (solo
lectura) y Topes de horas, Auditoría e Identidad institucional no se
numeran. Si entras a una pantalla numerada y todavía falta el dato
previo que necesita, un aviso bajo el título te lo explica ("Paso N de
la configuración inicial: primero necesitas registrar X") con un
enlace directo a esa otra pantalla; el aviso desaparece en cuanto el
dato ya existe.

---

## Administrador

Tiene acceso a todo el sistema. Además de todo lo que puede hacer
Coordinación, exclusivamente el Administrador puede:

- **Usuarios** (menú "Usuarios"): crear cuentas, asignar uno o varios
  roles, y activar/desactivar cuentas sin borrar su historial. No puedes
  desactivar tu propia cuenta. El formulario también incluye tipo de
  documento y programa de adscripción — obligatorios si la cuenta tiene
  rol Docente y/o Líder, opcionales para el resto. Si editas el programa
  de alguien que ya tiene asignaciones o liderazgos vigentes en el
  periodo activo, un aviso te recuerda que ese cambio solo afecta los
  filtros de Coordinación e Informes, nunca su distribución ni sus
  liderazgos reales. Para Docente/Líder también puedes indicar fecha de
  inicio y fin de la vinculación — opcionales para Planta y los tipos de
  11M, **obligatorias** (con fin posterior o igual al inicio) para los
  tipos de 4M, que determinan qué entregables puede recibir ese docente
  (ver "Distribución" y "Entregables" más abajo).
- **Auditoría** (menú "Auditoría"): consultar la bitácora de accesos,
  cargas, envíos, revisiones, aprobaciones, devoluciones y cambios
  administrativos, con filtros por usuario, acción y rango de fechas.
  Cada registro tiene un botón "Ver detalle" con la información completa
  (incluido el valor anterior y nuevo de cada campo modificado, cuando
  esté disponible) y la lista filtrada se puede exportar a PDF o Excel.
  Es de solo lectura: ningún usuario puede editar o borrar estos
  registros desde la aplicación. El rol Auditor también tiene acceso a
  esta pantalla (ver más abajo).
- **Reabrir una evidencia aprobada**: dentro del detalle de una revisión
  ya decidida, el botón "Reabrir (permiso especial)" permite que el
  docente vuelva a ajustarla. Es una acción excepcional que queda
  registrada en la auditoría. Exclusiva de Administrador — Coordinación
  no la tiene, ni siquiera en los dos casos de respaldo de la sección de
  Coordinación.

## Coordinación

Administra la configuración académica del periodo y consolida el
seguimiento. Desde el menú puede acceder a:

Cada cuenta de Coordinación queda limitada a su propio programa de
adscripción (el mismo campo "programa de adscripción" de su perfil,
solo editable por un Administrador): en Líderes, Distribución y
Usuarios (incluida la importación masiva), el selector de programa
solo le muestra el suyo, ya preseleccionado, y guardar con cualquier
otro programa se rechaza aunque se fuerce desde fuera del formulario.
Si tu cuenta de Coordinación no tiene ningún programa asignado, estas
pantallas muestran un aviso y no permiten crear nada hasta que un
Administrador te asigne uno. El Administrador no tiene esta
limitación: siempre puede elegir cualquier programa.

- **Periodos**: crear periodos académicos y avanzar su estado
  (Planeación → Activo → Cerrado → Archivado). Las fechas de un periodo
  solo se pueden editar mientras está en planeación. Cerrar un periodo
  bloquea la creación y edición ordinaria de distribución, líderes y
  entregables asociados a él; reabrirlo desde "Cerrado" es una
  excepción que también queda auditada.
- **Catálogos** (menú desplegable "Catálogos"): Componentes,
  Subcomponentes, Actividades, Programas y Compromisos transversales.
  Todo se activa/desactiva, nunca se borra, para no alterar el
  histórico de periodos ya cerrados.
- **Crear varios a la vez** (ajuste del 15 de diciembre, extendido a todos
  los catálogos): en "Catálogos > Componentes", "Programas", "Compromisos
  transversales", "Subcomponentes" y "Actividades", el formulario de
  creación admite varios nombres en un solo envío (hasta 30). Escribe un
  nombre y pulsa coma o Enter para convertirlo en una etiqueta; también
  puedes pegar una lista copiada de Excel o Word (se separa sola por
  comas y saltos de línea). Debajo del campo aparece una vista previa con
  cuántos registros se crearán y, en rojo, cualquier nombre repetido en
  la lista, ya existente en el catálogo (activo o inactivo) o demasiado
  largo — corrígelos antes de guardar: si queda alguno marcado, no se
  crea ninguno. Los nombres con una coma dentro no se admiten en este
  modo. En Subcomponentes, el Componente se elige una sola vez y se
  aplica a todos los nombres del lote (el mismo nombre sí puede repetirse
  bajo un Componente distinto). En Actividades, el Componente, el
  Subcomponente (opcional) y si son "Obligatoria" también se eligen una
  sola vez para todo el lote; la descripción no se pide al crear en lote
  — se añade después, editando cada actividad. Editar sigue siendo de un
  registro a la vez, con su campo de nombre y (en Actividades) de
  descripción de siempre.
- **Distribución**: registrar qué actividad tiene asignada cada docente
  en cada periodo, con sus horas en **horas académicas de 45 minutos**,
  con hasta 2 decimales (con coma o con punto, p. ej. 5,33 u 8,5) —
  también admite asignaciones menores a 1 hora (no determinan la
  cantidad de entregables, pero sí se validan contra el tope semanal del
  tipo de vinculación del docente, sumando todas sus asignaciones del
  periodo en todos los programas, ver abajo). El formulario muestra el
  total semanal, el tope, las horas disponibles y el acumulado del
  semestre (el total semanal × 17 semanas) mientras se escribe. Al final
  de la distribución semanal de un docente en un periodo se puede fijar
  una fracción adicional de 0,33 (15 min) o 0,66 (30 min) sobre su
  total — a diferencia de antes, se puede editar o dejar en "Sin
  fracción" cuantas veces haga falta mientras el periodo no esté
  cerrado, siempre pidiendo confirmación antes de guardar. Si el
  docente no tiene tipo de vinculación definido, la pantalla avisa que
  el tope no se está validando, pero nunca bloquea el guardado. Si es un
  docente de 4 meses, la pantalla también avisa (sin bloquear) que solo
  recibirá los entregables de esa actividad cuyas fechas se crucen con
  su vinculación (ver "Usuarios").
- **Topes de horas** (menú "Topes de horas"): el tope semanal de cada
  uno de los 5 tipos de vinculación — Planta, Tiempo completo 11M,
  Medio tiempo 11M, Tiempo completo 4M y Medio tiempo 4M ("11M" = de
  febrero a diciembre; "4M" = 4 meses por semestre, según las fechas de
  vinculación del docente) — editable por Administrador y Coordinación.
  Planta/Tiempo completo (11M y 4M) topan en 40 horas de 60 min por
  semana (2.400 min); Medio tiempo (11M y 4M) en 20 horas de 60 min
  (1.200 min). El tipo de vinculación de cada docente se asigna desde
  Usuarios.
- **Usuarios** (menú "Usuarios", botón "Importar docentes" — exclusivo
  de Coordinación, sin acceso para Administrador): carga masiva de
  cuentas Docente/Líder/Auditor desde una plantilla Excel descargable.
  Columnas obligatorias: tipo y número de documento, nombre completo,
  correo institucional, código de programa, roles y estado. Columnas
  opcionales, que una fila puede dejar en blanco sin afectar su validez
  (y que, al dejarlas en blanco en una actualización, nunca borran el
  valor que esa persona ya tenía): tipo de vinculación (con fecha de
  inicio y fin — obligatorias solo para los tipos de 4 meses); y el
  bloque «¿Es líder?» — en «Sí» exige además la misional o proceso que
  lidera, el periodo y la fecha desde, y crea el liderazgo
  correspondiente (alcance todo el programa, vigente, sin fecha de fin)
  además de garantizar el rol Líder aunque la columna de roles no lo
  incluya; en «No» o vacío nunca crea ningún liderazgo, aunque de todos
  modos lleguen valores en esas 3 columnas (se avisa en el resumen, sin
  bloquear la fila). Antes de confirmar se muestra una vista previa fila
  por fila con su validación; al confirmar, un resumen de
  creadas/actualizadas/sin cambios/rechazadas/con advertencia, y un
  reporte descargable solo de las filas rechazadas con su motivo
  específico. Un documento o correo que ya existe se trata como
  actualización, nunca como duplicado; reimportar el mismo archivo no
  vuelve a crear nada (ni cuentas ni liderazgos) si no hay cambios
  reales. Las cuentas creadas reciben un correo para fijar su propia
  contraseña.
- **Líderes**: asignar uno o varios líderes a una actividad puntual o a
  todo un programa, con fecha de inicio y fin de su vigencia.
  - **Reemplazar/Designar líder** (botón en cada fila, solo mientras el
    periodo de ese liderazgo esté en planeación o activo): para cuando
    alguien se retira o no puede continuar. Elige el nuevo líder (si no
    tiene el rol Líder todavía, se le asigna automáticamente), la fecha
    efectiva del cambio (no puede ser anterior al inicio del liderazgo
    vigente, si hay uno) y, opcionalmente, el motivo. El botón dice
    "Reemplazar líder" si el ámbito tiene hoy un líder vigente (su
    liderazgo termina el día anterior a la fecha efectiva) o "Designar
    líder" si nadie lo tiene en este momento. Desde la fecha efectiva,
    el nuevo líder ya puede revisar los pendientes de ese ámbito —
    incluidas evidencias enviadas antes del cambio que seguían sin
    revisar — y el líder anterior deja de verlas como suyas. Las
    revisiones ya decididas conservan quién las hizo y cuándo, sin
    importar que su liderazgo haya terminado. Se notifica por correo al
    nuevo líder y a Coordinación, y queda registrado en la bitácora.
- **Entregables** y **Plantillas de entregables**: crear entregables
  ligados a una actividad (para todos los docentes de esa actividad o
  para un subconjunto elegido) o como compromiso transversal
  (independiente de la distribución). Una plantilla permite reutilizar
  la misma configuración (tipos de evidencia, formatos, criterio de
  cumplimiento) en varios entregables sin volver a escribirla.
  - **Elegir la actividad** (ajuste del 15 de diciembre): en el paso
    "Vinculación" primero se filtra por componente y subcomponente —
    igual que en Líderes — para acotar el listado antes de elegir la
    actividad; esos dos filtros son solo de interfaz y no se guardan. La
    actividad en sí se elige al inicio del paso "Información general",
    ya no en "Vinculación". Mientras no se elige un componente, el
    selector de actividad no ofrece ninguna opción.
  - **Nombre autocompletado**: al elegir la actividad, el campo "Nombre"
    se llena automáticamente con el nombre de esa actividad, pero sigue
    siendo editable. Si se escribe el nombre a mano, cambiar de actividad
    después ya no lo vuelve a sobrescribir. Cargar una plantilla sí
    reemplaza el nombre (y lo deja fijo frente a nuevos cambios de
    actividad) porque es una elección deliberada de contenido; volver a
    "Sin plantilla" reactiva el autocompletado según la actividad elegida
    en ese momento. Al editar un entregable ya guardado, su nombre nunca
    se sobrescribe por este autocompletado, aunque se cambie de
    actividad.
  - **Entrega del intersemestral**: una casilla (también disponible en
    la plantilla, como valor por defecto) marca un entregable como
    propio del periodo intersemestral — solo puede llegar a docentes de
    11 meses (Planta, Tiempo completo 11M, Medio tiempo 11M); a un
    docente de 4 meses nunca se le asigna, sin importar sus fechas de
    vinculación. Se identifica con la insignia "Intersemestral" en el
    listado de entregables y en el detalle que ve el docente y el
    líder. Para un docente de 4 meses (sin marcar como intersemestral),
    además solo se le asigna si el rango de fechas del entregable se
    cruza con su vinculación (ver "Usuarios") — si no se cruza, se
    excluye en silencio, sin ningún error en pantalla.
  - **Archivo(s) de referencia** (paso "Información general" del
    asistente): además de las instrucciones en texto, se puede adjuntar
    hasta 3 archivos (plantilla, instructivo o formato — máx. 10 MB c/u,
    formatos PDF, Word, JPG o PNG) que el docente podrá descargar junto
    con el entregable. "Quitar" un archivo no lo borra: deja de estar
    disponible, pero su registro se conserva.
- **Informes** (menú desplegable "Informes"): los cuatro informes
  mínimos — individual por docente, por actividad, de compromisos
  transversales y consolidado por periodo — cada uno exportable a PDF
  y Excel.
- **Revisión**: el líder vigente de la actividad es siempre quien
  aprueba o devuelve una evidencia. Coordinación (y también
  Administrador) respaldan dos casos puntuales donde estructuralmente no
  puede haber un líder que decida: evidencias de **compromisos
  transversales** (no dependen de una actividad, así que nunca tienen un
  líder propio) y evidencias de una **actividad sin ningún líder vigente
  en este momento** (nadie fue asignado, o su liderazgo ya terminó). En
  cuanto un líder vigente cubre esa actividad, vuelve a ser el único
  revisor — este respaldo nunca compite con uno, solo cubre su ausencia,
  y fuera de estos dos casos Coordinación sigue recibiendo "no
  autorizado" igual que antes. Coordinación también recibe el aviso por
  correo cuando una evidencia se envía y nadie lidera ese ámbito en ese
  momento, para poder gestionar que se asigne un líder.
- **Evidencias exentas** (menú "Revisión" → `/reviews/exempt`): a
  diferencia del Líder, aquí Coordinación (y Administrador) ven **todas**
  las evidencias exentas de cualquier actividad o compromiso
  transversal, sin estar acotadas a un ámbito propio — pensado para hacer
  seguimiento global de las exenciones, no solo de lo que cada uno
  revisaría directamente.
- **Panel de coordinación** (en el Dashboard): conteo de evidencias por
  estado y el % de avance de cada docente en el periodo seleccionado.

## Líder

Ve y gestiona únicamente lo que le corresponde según sus liderazgos
vigentes (toda una actividad, o todas las actividades de un programa
completo, para un periodo dado).

- **Revisión** (menú "Revisión"): bandeja de evidencias enviadas por los
  docentes de su ámbito, pendientes de decisión. Al abrir una, puede ver
  la descripción del entregable, los archivos/enlaces adjuntos, el o los
  archivos de referencia del entregable (si tiene alguno) y:
  - **Aprobar** (la observación es opcional).
  - **Devolver** (la observación es **obligatoria** — debe explicar qué
    debe ajustar el docente).
  Cada decisión queda en el histórico de revisiones de esa evidencia,
  visible tanto para el líder como para el propio docente.
- **Evidencias exentas** (menú "Revisión" → tarjeta "Exentas" del
  Dashboard, o directamente en `/reviews/exempt`): listado de solo
  lectura (sin botones de acción) de las evidencias que quedaron exentas
  dentro de su ámbito (a diferencia de Coordinación/Administrador, que
  ven todas) — docente, entregable, actividad, fecha límite, desde
  cuándo está exenta y el motivo. Antes, una exención solo se avisaba por
  correo; ahora también queda visible en pantalla.
- **Mi ámbito** (menú "Mi ámbito" → `/my-leadership`): listado de solo
  lectura (sin ninguna acción) de sus propios liderazgos — actividad (o
  "Todo el programa" si el liderazgo cubre un programa completo sin
  acotar a una actividad puntual), componente, periodo, fecha de inicio
  y fin, y si está vigente hoy. Solo ve sus propias asignaciones; ningún
  otro rol tiene acceso a esta pantalla.
- **Panel líder** (en el Dashboard): cuántas evidencias tiene pendientes
  de revisar, una tabla de cumplimiento por actividad, y la tarjeta
  "Exentas" (siempre visible, también en 0) con el conteo de su ámbito —
  para cada docente de su ámbito, cuántos entregables obligatorios tiene
  aprobados sobre el total.
- Un líder **nunca puede revisar su propia evidencia**, aunque también
  tenga rol de docente sobre esa misma actividad.
- **Entregables** y **Plantillas de entregables** (menú "Gestión
  académica" → "Entregables"/"Plantillas de entregables"): puede
  **crear y editar** entregables y plantillas, sin depender de
  Coordinación/Administrador, dentro de su propio ámbito — nunca ve ni
  puede tocar el resto de Gestión académica (Periodos, Distribución,
  Líderes, Catálogos, Topes de horas, Auditoría, Informes).
  - **Ámbito**: solo el periodo y la actividad cubiertos por alguno de
    sus liderazgos vigentes (si el liderazgo trae una actividad
    puntual, solo esa; si cubre todo el programa, cualquier actividad
    con asignación docente real en ese programa+periodo). Esto se
    revalida en cada acción (nunca se guarda en caché): si pierde el
    liderazgo vigente, pierde el acceso de inmediato, incluso sobre lo
    que ya había creado.
  - **No puede** crear ni editar entregables de **compromiso
    transversal** (sin actividad) — esos quedan exclusivos de
    Coordinación/Administrador, igual que elegir destinatarios
    "Todos" fuera de su ámbito o seleccionar uno ajeno a él (se
    rechaza al guardar, aunque la petición venga manipulada).
  - **Autoría**: tanto en entregables como en plantillas, solo puede
    **editar, eliminar, publicar/despublicar, gestionar destinatarios
    y gestionar archivos de referencia** de los que **él mismo creó**
    (columna `created_by`). Los entregables/plantillas de otro líder,
    de Coordinación o de Administrador, dentro de su mismo ámbito, los
    **ve en el listado** (con quién los creó, columna "Creado por"),
    pero solo con el icono "Ver" — sin edición, eliminación ni
    gestión de destinatarios. Un filtro "Solo los míos" permite
    acotar cualquiera de las 2 pantallas a solo lo propio. Un
    entregable o plantilla ya existente antes de este cambio (sin
    autor registrado) queda exclusivo de Coordinación/Administrador,
    aunque caiga dentro de su ámbito.
  - **Plantillas**: puede **ver todas** (son contenido genérico, no
    ligado a programa ni actividad), pero solo **editar/eliminar las
    que él mismo creó**.
  - **Eliminar**: ya no es exclusivo de Administrador — el líder
    también puede eliminar sus propios entregables y plantillas,
    sujeto a las mismas restricciones de dependencias que ya existen
    (ej. no se puede eliminar un entregable que ya tiene evidencia).
    Coordinación sigue sin poder eliminar ninguno de los 2.
  - Sin ningún liderazgo vigente, ambas pantallas muestran un aviso
    ("No tienes un liderazgo vigente; contacta al administrador") y no
    permiten crear nada — y, desde este cambio, tampoco editar ni
    eliminar lo que ya había creado mientras lo tuvo.

## Docente

- **Mis entregables** (menú "Mis entregables"): lista de todo lo que
  tiene asignado, agrupada por actividad (o "Compromisos transversales"
  para lo que no depende de una actividad), con su fecha límite y
  estado (Pendiente, Borrador, Enviado, Requiere ajustes, Aprobado,
  Vencido, Exento).
- Al entrar a un entregable puede:
  - **Descargar el o los archivos de referencia** (si Coordinación/
    Administrador adjuntaron alguno): aparecen junto a las instrucciones,
    con el nombre y tamaño reales de cada archivo.
  - Adjuntar lo que el entregable permita: archivo(s), texto y/o
    enlace(s), según su configuración.
  - **Guardar borrador** cuantas veces quiera mientras no lo haya
    enviado.
  - **Enviar evidencia**: acción explícita que exige confirmación. El
    sistema exige al menos un tipo de evidencia con contenido antes de
    permitir el envío.
  - Una vez enviada, la evidencia queda protegida: no se puede editar
    directamente. Si el líder la devuelve, el docente puede volver a
    editarla — al reenviarla se crea una **versión nueva**, sin borrar
    la anterior. El docente ve el motivo de la devolución (la
    observación del líder) directamente en la pantalla del entregable.
  - **Vencido no siempre bloquea el envío**: la fecha límite solo marca
    el atraso. Mientras el periodo siga Activo y no se haya pasado la
    fecha de cierre del entregable (si tiene una definida), el docente
    todavía puede completar y enviar una evidencia Vencida — queda
    registrada como entrega tardía, pero no cuenta como cumplida hasta
    que el líder la apruebe. Pasada la fecha de cierre, o si el periodo
    ya no está Activo, el envío queda bloqueado y la pantalla explica
    cuál de las dos cosas lo impide.
  - **Marcarse como exento**: si otra prioridad le impide cumplir esta
    entrega (carga académica adicional, un percance, etc.), el propio
    docente puede marcarla como exenta explicando por qué — ya no queda
    obligado a enviarla ni cuenta en su % de avance. Disponible en
    cualquier estado salvo **Enviado** y **Aprobado** (incluye Pendiente,
    Borrador, Requiere ajustes y Vencido): si ya la envió, debe esperar a
    que su líder la revise o la devuelva primero; una evidencia ya
    aprobada no se puede eximir. El motivo
    queda visible en la propia pantalla del entregable mientras dure la
    exención, y se le avisa por correo al líder (o a Coordinación, si
    nadie lidera ese ámbito en ese momento). El docente puede quitar su
    propia exención en cualquier momento (vuelve a Pendiente). Un
    Administrador o Coordinación también pueden marcar o quitar la
    exención de un docente, con el mismo requisito de motivo.
- **Panel docente** (en el Dashboard): conteo de sus entregables por
  estado, su % de avance (solo sobre los obligatorios), y sus próximos
  vencimientos de los siguientes 14 días.

## Auditor

Rol de solo consulta, pensado para revisión externa o institucional:

- **Informes** (menú "Informes"): acceso a los cuatro informes mínimos
  y sus exportaciones a PDF/Excel, igual que Coordinación.
- **Auditoría** (menú "Auditoría"): mismo acceso de solo lectura que
  Administrador — consultar la bitácora con sus filtros, ver el detalle
  de un registro y exportarla a PDF/Excel.
- **Panel de coordinación** (en el Dashboard): el mismo consolidado por
  estado y por docente que ve Coordinación.
- Puede consultar el detalle de cualquier evidencia entrando a su URL
  directa (por ejemplo, desde un enlace compartido en un informe), pero
  **no puede aprobarla, devolverla ni editarla** — solo verla.
- No tiene acceso a los formularios de gestión (usuarios, catálogos,
  distribución, líderes, entregables).

---

## Preguntas frecuentes

**¿Por qué no puedo iniciar sesión?**
Verifica que el correo y la contraseña sean correctos. Si el sistema
indica que tu cuenta fue desactivada, contacta a un Administrador — solo
él puede reactivarla.

**Cargué un archivo y no puedo reemplazarlo.**
Antes de enviar la evidencia sí puedes quitar y volver a adjuntar
archivos ("Quitar" junto a cada archivo). Una vez que le das "Enviar
evidencia", queda protegida; si necesitas corregir algo después de
enviarla, debes esperar a que el líder la revise y, si aplica, la
devuelva para que puedas ajustarla.

**¿Las horas que me asignaron determinan cuántos entregables tengo?**
No. Las horas asignadas en la distribución docente son solo información
de dedicación — la cantidad y tipo de entregables de una actividad la
define quien la crea (Coordinación), independientemente de las horas.

**¿Por qué mi % de avance no sube aunque ya envié todo?**
El % de avance solo cuenta entregables **obligatorios** que ya fueron
**aprobados** por el líder — un entregable enviado pero aún no revisado,
o un entregable opcional, no suma al porcentaje.
