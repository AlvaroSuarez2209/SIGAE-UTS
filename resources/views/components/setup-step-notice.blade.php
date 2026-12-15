@props(['route'])

{{--
    Ajustes del 15 de diciembre, prompt 2: aviso de contexto bajo el título
    de una pantalla numerada (ver App\Services\SetupSteps), visible solo
    cuando a esta pantalla le falta un dato previo real. Reutiliza
    x-empty-state (mismo lenguaje visual que el resto del sistema) en vez
    de un patrón de alerta nuevo.
--}}
@php
    $step = \App\Services\SetupSteps::forRoute($route);
    $noticeTitle = $step ? "Paso {$step['order']} de la configuración inicial" : null;
    $noticeDescription = $step && $step['missing'] ? "Primero necesitas registrar {$step['missing']['label']}." : null;
@endphp

@if ($step && $step['missing'])
    <x-empty-state
        icon="alert-triangle"
        :title="$noticeTitle"
        :description="$noticeDescription"
        class="mb-6 rounded-md border border-border-subtle bg-surface-muted"
    >
        <x-slot:action>
            <a href="{{ route($step['missing']['route']) }}" class="btn-primary">
                Ir a {{ $step['missing']['label'] }}
            </a>
        </x-slot:action>
    </x-empty-state>
@endif
