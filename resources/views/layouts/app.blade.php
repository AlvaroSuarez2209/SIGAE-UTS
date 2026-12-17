<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- $title llega vía Livewire (#[Title('Sección')] en el componente de
         página, ver Livewire\Features\SupportPageComponents), nunca se
         concatena "- SIGAE-UTS" a mano en cada componente. --}}
    <title>{{ ($title ?? null) ? "{$title} - SIGAE-UTS" : 'SIGAE-UTS' }}</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('favicon-180.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
{{--
    Corrección al diseño, punto 2 (scroll doble): "body" solo tenía
    min-h-screen, sin overflow — el wrapper interior (h-screen
    overflow-hidden, más abajo) clips visualmente su propio contenido,
    pero NO evita que el documento (html/body) registre su propio
    overflow "scrollable" cuando hay suficiente contenido vertical
    dentro de <main> (confirmado con Playwright: document.documentElement
    .scrollHeight crece con el contenido aunque el wrapper interior nunca
    cambia de tamaño — un escape de overflow a través de flex/overflow-hidden
    anidados, no un bug de este rediseño en particular). El síntoma real:
    con el mouse sobre una zona sin su propio scroll (la barra lateral, los
    márgenes), la rueda del mouse scrollea el documento completo en vez de
    quedar contenida en <main>, desplazando visualmente la barra lateral
    hacia arriba. overflow-hidden en "body" (solo con sesión — la pantalla
    de login nunca tuvo este problema y no debe perder su scroll normal si
    su contenido alguna vez excede la ventana) basta para bloquear ese
    escape sin tocar "html" ni el wrapper existente.
--}}
<body class="min-h-screen bg-surface-muted font-sans text-text-primary antialiased @auth overflow-hidden @endauth">
    @php
        $user = auth()->user();
        $isTeacher = $user?->hasRole('teacher') ?? false;
        $isAdmin = $user?->hasRole(\App\Enums\RoleName::Administrator) ?? false;
        $isCoordination = $user?->hasAnyRole(['administrator', 'coordination']) ?? false;
        // Prompt 5 (revisores asignados y reparto), RF2/RF17: un Docente
        // sin ningún otro rol también ve "Revisión" en cuanto queda como
        // revisor asignado de algo — ser revisor no depende de ningún rol.
        $isReviewer = ($user?->hasAnyRole(['administrator', 'coordination', 'leader']) ?? false)
            || ($user?->isAssignedReviewerOfAnything() ?? false);
        $isLeader = $user?->hasRole('leader') ?? false;
        $canSeeReports = $user?->hasAnyRole(['administrator', 'coordination', 'auditor']) ?? false;
        $canSeeAudit = $user?->hasAnyRole(['administrator', 'auditor']) ?? false;

        $navGroups = collect([
            [
                'title' => 'Seguimiento',
                // "Mis entregables" es exclusivo del rol Docente (manual de
                // usuario, sección "Docente") — antes se mostraba siempre,
                // sin importar el rol, igual que ya pasa con "Revisión"
                // justo abajo (ese sí ya estaba condicionado a $isReviewer).
                'links' => collect([
                    $isTeacher ? ['route' => 'my-deliverables.index', 'label' => 'Mis entregables', 'icon' => 'document'] : null,
                    $isReviewer ? ['route' => 'reviews.index', 'label' => 'Revisión', 'icon' => 'inbox'] : null,
                    // Prompt 5 (revisores asignados y reparto), RF20:
                    // exclusiva de Coordinación/Administrador, igual que su
                    // ruta — nunca para un líder, aunque también sea revisor.
                    $isCoordination ? ['route' => 'reviews.workload', 'label' => 'Carga de revisores', 'icon' => 'chart-bar'] : null,
                    $isLeader ? ['route' => 'my-leadership.index', 'label' => 'Mi ámbito', 'icon' => 'shield-check'] : null,
                ])->filter(),
            ],
            // Ajuste del 15 de diciembre (numeración ascendente del menú):
            // Catálogos, Administración y Gestión académica quedan en este
            // orden —antes era Gestión académica, Catálogos, Informes,
            // Administración— porque es el único orden de secciones que
            // deja los números de App\Services\SetupSteps leyéndose 1, 2,
            // 3... de arriba hacia abajo sin partir ninguna sección:
            // Asignaciones y Liderazgos (Gestión académica) necesitan que
            // ya existan Programas/Componentes/Actividades (Catálogos) y
            // Usuarios (Administración), así que esas dos secciones deben
            // quedar completas antes de Gestión académica.
            $isCoordination ? [
                'title' => 'Catálogos',
                'links' => collect([
                    ['route' => 'catalogs.hierarchy', 'label' => 'Vista jerárquica', 'icon' => 'chart-bar'],
                    ['route' => 'catalogs.program-units', 'label' => 'Programas', 'icon' => 'list'],
                    ['route' => 'catalogs.components', 'label' => 'Componentes', 'icon' => 'list'],
                    ['route' => 'catalogs.subcomponents', 'label' => 'Subcomponentes', 'icon' => 'list'],
                    ['route' => 'catalogs.activities', 'label' => 'Actividades', 'icon' => 'list'],
                    ['route' => 'catalogs.cross-cutting-commitments', 'label' => 'Compromisos transversales', 'icon' => 'list'],
                ]),
            ] : null,
            ($isAdmin || $canSeeAudit || $isCoordination) ? [
                'title' => 'Administración',
                // "Auditoría" también es del rol Auditor (manual de
                // usuario, sección "Auditor"; ruta ya protegida con
                // 'role:administrator,auditor') — antes dependía solo de
                // $isAdmin, igual que el resto del grupo, así que un
                // Auditor sin otro rol nunca lo veía. Revisión de la
                // directora, punto 8: Usuarios pasa a ser también de
                // Coordinación ($isCoordination ya cubre Administrador o
                // Coordinación); Identidad institucional sigue exclusiva
                // de Administrador.
                'links' => collect([
                    $isCoordination ? ['route' => 'admin.users.index', 'label' => 'Usuarios', 'icon' => 'users'] : null,
                    $isCoordination ? ['route' => 'admin.employment-type-hour-limits.index', 'label' => 'Topes de horas', 'icon' => 'clock'] : null,
                    $canSeeAudit ? ['route' => 'admin.audit-logs.index', 'label' => 'Auditoría', 'icon' => 'shield-check'] : null,
                    $isAdmin ? ['route' => 'admin.settings.institution', 'label' => 'Identidad institucional', 'icon' => 'pencil'] : null,
                ])->filter(),
            ] : null,
            // Ajuste de permisos (líder en Entregables/Plantillas): el líder
            // sin rol de Coordinación/Administrador solo ve estos 2 enlaces
            // de "Gestión académica" (nunca Periodos/Distribución/Líderes) —
            // la numeración se recalcula más abajo ($visibleStepRanks) para
            // que le queden consecutivos desde 1, no 10/11 como ve
            // Coordinación/Administrador.
            ($isCoordination || $isLeader) ? [
                'title' => 'Gestión académica',
                'links' => collect([
                    $isCoordination ? ['route' => 'periods.index', 'label' => 'Periodos', 'icon' => 'clock'] : null,
                    $isCoordination ? ['route' => 'distribution.index', 'label' => 'Distribución', 'icon' => 'link'] : null,
                    $isCoordination ? ['route' => 'leaderships.index', 'label' => 'Líderes', 'icon' => 'shield-check'] : null,
                    ($isCoordination || $isLeader) ? ['route' => 'deliverable-templates.index', 'label' => 'Plantillas de entregables', 'icon' => 'document'] : null,
                    ($isCoordination || $isLeader) ? ['route' => 'deliverables.index', 'label' => 'Entregables', 'icon' => 'paperclip'] : null,
                ])->filter(),
            ] : null,
            $canSeeReports ? [
                'title' => 'Informes',
                'links' => collect([
                    ['route' => 'reports.teacher', 'label' => 'Individual por docente', 'icon' => 'chart-bar'],
                    ['route' => 'reports.activity', 'label' => 'Por actividad', 'icon' => 'chart-bar'],
                    ['route' => 'reports.cross-cutting', 'label' => 'Compromisos transversales', 'icon' => 'chart-bar'],
                    ['route' => 'reports.consolidated', 'label' => 'Consolidado por periodo', 'icon' => 'chart-bar'],
                ]),
            ] : null,
        ])->filter();

        // Los badges "Paso N" deben leerse consecutivos desde 1 sobre lo que
        // el usuario ACTUAL en verdad ve (ver ajuste de permisos del líder:
        // antes de esto, un líder viendo solo 2 de los 11 enlaces numerados
        // habría visto "10" y "11" tal cual, en vez de "1" y "2"). Para
        // Coordinación/Administrador (ven los 11), esto reproduce
        // exactamente los mismos números que SetupSteps::order() ya daba,
        // porque ya están en orden ascendente sin huecos.
        $routeOrders = $navGroups
            ->flatMap(fn ($group) => $group['links'])
            ->mapWithKeys(fn ($link) => [$link['route'] => \App\Services\SetupSteps::order($link['route'])])
            ->filter();

        $visibleStepRanks = $routeOrders->sort()->keys()->flip()->map(fn ($i) => $i + 1);
    @endphp

    @auth
    <div x-data="{ mobileOpen: false }" class="flex h-screen overflow-hidden">
        <!-- Sidebar (escritorio): h-screen, nunca la altura del contenido de
             la página — su propio nav hace scroll interno si hace falta, y
             la tarjeta de usuario queda anclada al fondo (mt-auto), no al
             fondo del documento. Ver docs/manual-diseno.md. -->
        <aside class="hidden h-screen w-72 shrink-0 flex-col border-r border-border-subtle bg-surface md:flex">
            {{-- Único de los 3 encabezados con logo (los otros 2 son barras
                 móviles compactas de una sola línea) con espacio natural
                 para el nombre institucional debajo — Prioridad 3.
                 min-h-20 (no h-20 fijo): un nombre largo envuelve a 2
                 líneas (ver InstitutionBrandHeader) en vez de recortarse a
                 1 con "..." — el contenedor crece lo que haga falta.
                 <livewire:institution-brand-header>, no Blade estático:
                 así un guardado en "Identidad institucional" se refleja al
                 instante vía el evento 'institution-settings-updated', sin
                 recargar la página. --}}
            <div class="flex min-h-20 shrink-0 flex-col justify-center gap-0.5 border-b border-border-subtle px-6 py-3">
                <livewire:institution-brand-header key="brand-sidebar-desktop" :with-caption="true" />
            </div>

            <nav class="flex-1 space-y-8 overflow-y-auto px-4 py-6">
                @foreach ($navGroups as $group)
                    <div>
                        <p class="px-2 text-xs font-semibold uppercase tracking-wide text-text-secondary">{{ $group['title'] }}</p>
                        <div class="mt-2 space-y-1">
                            @foreach ($group['links'] as $link)
                                @php
                                    $active = request()->routeIs($link['route'].'*');
                                    $setupOrder = $visibleStepRanks->get($link['route']);
                                @endphp
                                <a
                                    href="{{ route($link['route']) }}"
                                    @class([
                                        'flex items-center gap-3 rounded-md border-l-4 px-3 py-2.5 text-base font-medium',
                                        'border-l-brand-primary bg-brand-primary-subtle text-brand-primary' => $active,
                                        'border-l-transparent text-text-primary hover:bg-surface-muted' => ! $active,
                                    ])
                                >
                                    <x-icon :name="$link['icon']" class="h-5 w-5 shrink-0" />
                                    {{ $link['label'] }}
                                    @if ($setupOrder)
                                        <span
                                            class="ml-auto flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-brand-primary-subtle text-xs font-semibold text-brand-primary"
                                            aria-label="Paso {{ $setupOrder }}"
                                        >{{ $setupOrder }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </nav>

            <div class="mt-auto shrink-0 border-t border-border-subtle p-5">
                <livewire:user-name key="sidebar-desktop-user-name" />
                <span class="badge mb-3 whitespace-normal bg-brand-primary-subtle text-brand-primary">
                    {{ $user->roles->pluck('label')->join(', ') }}
                </span>
                <div class="space-y-1">
                    <a href="{{ route('profile') }}" class="-mx-2 flex items-center gap-2 rounded-md px-2 py-1.5 text-base font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-brand-primary focus-visible:bg-surface-muted focus-visible:text-brand-primary">
                        <x-icon name="user" class="h-5 w-5" />
                        Mi perfil
                    </a>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="-mx-2 flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-base font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-brand-primary focus-visible:bg-surface-muted focus-visible:text-brand-primary">
                            <x-icon name="logout" class="h-5 w-5" />
                            Cerrar sesión
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <!-- Drawer móvil -->
        <div x-show="mobileOpen" x-cloak class="fixed inset-0 z-40 md:hidden">
            <div class="fixed inset-0 bg-text-primary/40" @click="mobileOpen = false"></div>
            <aside class="fixed inset-y-0 left-0 flex w-72 flex-col bg-surface shadow-xl">
                <div class="flex h-20 items-center justify-between border-b border-border-subtle px-6">
                    <livewire:institution-brand-header key="brand-sidebar-mobile-drawer" :clickable="false" />
                    <button type="button" @click="mobileOpen = false" aria-label="Cerrar menú">
                        <x-icon name="x" class="h-6 w-6 text-text-secondary" />
                    </button>
                </div>
                <nav class="flex-1 space-y-8 overflow-y-auto px-4 py-6">
                    @foreach ($navGroups as $group)
                        <div>
                            <p class="px-2 text-xs font-semibold uppercase tracking-wide text-text-secondary">{{ $group['title'] }}</p>
                            <div class="mt-2 space-y-1">
                                @foreach ($group['links'] as $link)
                                    @php
                                        $active = request()->routeIs($link['route'].'*');
                                        $setupOrder = $visibleStepRanks->get($link['route']);
                                    @endphp
                                    <a
                                        href="{{ route($link['route']) }}"
                                        @class([
                                            'flex items-center gap-3 rounded-md border-l-4 px-3 py-2.5 text-base font-medium',
                                            'border-l-brand-primary bg-brand-primary-subtle text-brand-primary' => $active,
                                            'border-l-transparent text-text-primary hover:bg-surface-muted' => ! $active,
                                        ])
                                    >
                                        <x-icon :name="$link['icon']" class="h-5 w-5 shrink-0" />
                                        {{ $link['label'] }}
                                        @if ($setupOrder)
                                            <span
                                                class="ml-auto flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-brand-primary-subtle text-xs font-semibold text-brand-primary"
                                                aria-label="Paso {{ $setupOrder }}"
                                            >{{ $setupOrder }}</span>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </nav>
                <div class="mt-auto border-t border-border-subtle p-5">
                    <livewire:user-name key="sidebar-mobile-user-name" />
                    <span class="badge mb-3 whitespace-normal bg-brand-primary-subtle text-brand-primary">
                        {{ $user->roles->pluck('label')->join(', ') }}
                    </span>
                    <div class="space-y-1">
                        <a href="{{ route('profile') }}" class="-mx-2 flex items-center gap-2 rounded-md px-2 py-1.5 text-base font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-brand-primary focus-visible:bg-surface-muted focus-visible:text-brand-primary">
                            <x-icon name="user" class="h-5 w-5" />
                            Mi perfil
                        </a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="-mx-2 flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-base font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-brand-primary focus-visible:bg-surface-muted focus-visible:text-brand-primary">
                                <x-icon name="logout" class="h-5 w-5" />
                                Cerrar sesión
                            </button>
                        </form>
                    </div>
                </div>
            </aside>
        </div>

        {{-- Columna de contenido: altura de viewport propia, con su propio
             scroll vertical en <main> — completamente independiente del
             sidebar (que nunca se mueve ni cambia de tamaño con esto). El
             scroll horizontal de una tabla ancha se queda dentro de su
             propio .table-shell (overflow-x-auto), nunca aquí.

             Corrección al diseño, punto 3 (el selector de archivos
             recortaba el layout): <main> pasa de "flex-1 overflow-y-auto"
             (un hijo flex más, dentro de un flex-col) a position:absolute
             con inset — ya no es "el resto del espacio que le toca repartir
             al flexbox", es una caja con límites propios e inamovibles
             dentro de este contenedor (ahora position:relative). La razón:
             confirmado con Playwright, un <main> flex con overflow-y:auto
             SÍ se renderiza clipeado a 100vh visualmente, pero su overflow
             real seguía "escapando" hacia el documento (html.scrollHeight
             crecía con el contenido aunque el wrapper nunca cambiaba de
             tamaño) — overflow-hidden en el padre no bastaba para
             contenerlo (ver el commit del punto 2). Eso no se nota con la
             rueda del mouse (bloqueada aparte), pero el navegador SÍ puede
             seguir moviendo scrollTop del documento por código — y lo hace
             al enfocar el <input type="file"> oculto del selector de
             archivos (su scrollIntoView interno recorre TODOS los
             contenedores con overflow, documento incluido, aunque <main>
             ya haya scrolleado lo suficiente por su cuenta) — ni
             overflow-hidden ni overflow-clip en html/body lo evitan:
             confirmado que Chromium sigue permitiendo mover
             document.documentElement.scrollTop por código con cualquiera
             de los dos. Con position:absolute, <main> nunca tiene
             "overflow" que repartir ni medir — su scrollHeight de
             documento nunca excede el de la ventana, así que no hay nada
             que el navegador pueda ni necesite desplazar. --}}
        <div class="relative flex h-screen min-w-0 flex-1 flex-col overflow-hidden">
            <header class="flex h-18 shrink-0 items-center gap-4 border-b border-border-subtle bg-surface px-5 md:hidden">
                <button type="button" @click="mobileOpen = true" aria-label="Abrir menú">
                    <x-icon name="menu" class="h-7 w-7 text-text-secondary" />
                </button>
                {{-- Sin :clickable="false" a propósito, a diferencia del
                     drawer de abajo: esta es la única barra visible fuera
                     del drawer en móvil, y tocar el logo/nombre debe llevar
                     al dashboard de cualquier rol (ver InstitutionBrandHeader,
                     $clickable=true por defecto). --}}
                <livewire:institution-brand-header key="brand-sidebar-mobile-topbar" logo-class="h-8 w-8" gap="gap-2" />
            </header>

            <main class="absolute inset-x-0 bottom-0 top-18 min-w-0 overflow-y-auto px-6 py-8 sm:px-8 md:top-0 lg:px-10">
                <x-flash-message />
                {{ $slot }}
            </main>
        </div>
    </div>
    @else
        <main class="mx-auto max-w-6xl px-4 py-8">
            <x-flash-message />
            {{ $slot }}
        </main>
    @endauth

    <x-confirm-modal />

    @livewireScripts
</body>
</html>
