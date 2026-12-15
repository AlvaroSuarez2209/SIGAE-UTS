{{--
    Ajuste del 15 de diciembre: vista previa compartida por los 5
    catálogos con creación en lote (ver <x-tag-input> y
    App\Livewire\Catalogs\Concerns\CreatesCatalogRecordsInBulk). Compacta
    a propósito: los nombres van en una sola fila con wrap (como palabras
    separadas por espacio), no una línea por nombre — con pocos nombres
    ocupa un renglón; con muchos, crece hasta ~6 líneas visibles
    (max-h-36) y luego scrollea internamente.

    Props:
    - rows: el array que entrega namesPreview() del componente Livewire
      (list<array{value: string, problem: ?string}>).
    - max: límite de nombres por envío (p. ej. ComponentIndex::MAX_BULK_NAMES).
    - singular/plural: sustantivo para los mensajes ("componente"/
      "componentes", "actividad"/"actividades"...). plural por defecto es
      singular + "s" si no se pasa explícito (no sirve para "actividad" →
      "actividads", así que esos catálogos SIEMPRE deben pasar `plural`).
--}}
@props(['rows', 'max', 'singular', 'plural' => null])

@php
    $plural = $plural ?? $singular.'s';
    $validCount = collect($rows)->where('problem', null)->count();
@endphp

<div class="mt-2 rounded-md border border-border-subtle bg-surface-muted p-2 text-sm" aria-live="polite">
    @if (count($rows) === 0)
        <p class="text-text-secondary">Agrega al menos un nombre para crear.</p>
    @else
        <p class="font-medium text-text-primary">
            {{ $validCount === 1 ? "Se creará 1 {$singular}." : "Se crearán {$validCount} {$plural}." }}
        </p>
        @if (count($rows) > $max)
            <p class="mt-1 text-status-error">
                Supera el máximo de {{ $max }} {{ $plural }} por envío (tienes {{ count($rows) }}).
            </p>
        @endif
        <ul class="mt-1 flex max-h-36 flex-wrap gap-x-3 gap-y-1 overflow-y-auto">
            @foreach ($rows as $row)
                <li class="{{ $row['problem'] ? 'font-medium text-status-error' : 'text-text-secondary' }}">
                    {{ $row['value'] }}@if ($row['problem']) ({{ $row['problem'] }})@endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
