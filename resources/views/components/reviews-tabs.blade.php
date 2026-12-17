@props(['active'])

{{--
    Prompt 3 (la exención debe ser validada), RF15: "pestaña" compartida
    entre las 3 pantallas de /reviews — antes no existía ningún patrón de
    pestañas entre ellas (Bandeja y Evidencias exentas vivían sin ninguna
    navegación cruzada, solo enlazadas desde el Dashboard).
--}}
<div class="mb-6 flex gap-1 border-b border-border-subtle" role="tablist">
    @foreach ([
        'inbox' => ['route' => 'reviews.index', 'label' => 'Bandeja'],
        'exemption-requests' => ['route' => 'reviews.exemption-requests', 'label' => 'Solicitudes de exención'],
        'exempt' => ['route' => 'reviews.exempt', 'label' => 'Evidencias exentas'],
    ] as $key => $tab)
        <a
            href="{{ route($tab['route']) }}"
            role="tab"
            aria-selected="{{ $active === $key ? 'true' : 'false' }}"
            class="-mb-px border-b-2 px-4 py-2 text-sm font-medium {{ $active === $key ? 'border-brand-primary text-brand-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}"
        >
            {{ $tab['label'] }}
        </a>
    @endforeach
</div>
