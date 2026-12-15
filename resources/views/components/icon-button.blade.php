@props(['icon', 'label', 'variant' => 'neutral', 'href' => null])

{{--
    Ajustes del 15 de diciembre, prompt 3: botón de acción secundaria como
    icono con tooltip, para filas de tablas de gestión y vistas de
    creación/edición (NO para botones principales de formulario ni
    pantallas de docente/revisión — ver docs/manual-diseno.md).

    - El tooltip es un <span> propio posicionado con CSS puro: aparece con
      group-hover (mouse) Y group-focus-visible (teclado), nunca solo uno
      de los dos. title+aria-label quedan como respaldo nativo (táctil,
      lectores de pantalla que no procesan el tooltip custom).
    - sr-only con la misma etiqueta: assertSee('Editar') en las pruebas
      existentes sigue encontrando el texto, aunque visualmente sea un
      icono.
    - 40x40px (h-10 w-10) es el mínimo de área táctil pedido; el icono en
      sí queda centrado y más pequeño (h-5 w-5).
    - modo link (href) vs. button: mismo aspecto visual en los dos, para
      que wire:click (button) y rutas con href (link) se vean idénticos
      en una fila con ambos tipos de acción.
--}}
@php
    $variantClasses = match ($variant) {
        'danger' => 'text-status-error hover:bg-status-error-subtle hover:text-status-error-dark focus-visible:ring-status-error',
        'success' => 'text-status-success hover:bg-status-success-subtle focus-visible:ring-status-success',
        default => 'text-text-secondary hover:bg-surface-muted hover:text-brand-primary focus-visible:ring-brand-primary',
    };

    $baseClasses = 'group relative inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-md transition-colors '
        .'focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 '
        .$variantClasses;

    $tooltipClasses = 'pointer-events-none absolute -top-9 left-1/2 z-10 -translate-x-1/2 whitespace-nowrap rounded-md '
        .'bg-text-primary px-2 py-1 text-xs font-medium text-white opacity-0 shadow-md transition-opacity '
        .'group-hover:opacity-100 group-focus-visible:opacity-100';
@endphp

@if ($href)
    <a
        href="{{ $href }}"
        aria-label="{{ $label }}"
        title="{{ $label }}"
        {{ $attributes->merge(['class' => $baseClasses]) }}
    >
        <x-icon :name="$icon" class="h-5 w-5" />
        <span class="sr-only">{{ $label }}</span>
        <span class="{{ $tooltipClasses }}">{{ $label }}</span>
    </a>
@else
    <button
        type="button"
        aria-label="{{ $label }}"
        title="{{ $label }}"
        {{ $attributes->merge(['class' => $baseClasses]) }}
    >
        <x-icon :name="$icon" class="h-5 w-5" />
        <span class="sr-only">{{ $label }}</span>
        <span class="{{ $tooltipClasses }}">{{ $label }}</span>
    </button>
@endif
