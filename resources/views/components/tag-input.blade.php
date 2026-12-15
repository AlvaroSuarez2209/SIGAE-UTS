{{--
    Ajuste del 15 de diciembre: campo reutilizable para crear varios
    registros de un catálogo a la vez a partir de una lista de nombres
    (primer uso: Catálogos > Componentes). Cada nombre confirmado se
    vuelve una etiqueta (chip); el texto sin confirmar vive aparte, en
    otra propiedad Livewire, porque también cuenta al guardar (ver punto
    1 del ajuste: "al pulsar Guardar con texto pendiente, ese texto
    también se toma como una etiqueta más").

    Props:
    - wire-model (requerido): propiedad Livewire tipo array con las
      etiquetas ya confirmadas. Entangle en modo .live — cada etiqueta
      agregada o quitada dispara una petición de inmediato, para que una
      vista previa calculada en el servidor (p. ej. duplicados contra el
      catálogo) pueda reaccionar sin esperar a Guardar.
    - pending-model (requerido): propiedad Livewire tipo string con el
      texto todavía sin confirmar. Entangle normal (no .live): no hace
      falta una petición por cada tecla, solo que el servidor la vea en
      la siguiente petición (coma/Enter la confirma al vuelo; si no, la
      próxima petición de cualquier tipo —incluido Guardar— ya la trae).
    - label, help, placeholder: iguales a cualquier campo de formulario.
    - field: nombre del campo para `@error()` (por defecto, wire-model).

    Fuera del alcance de este componente a propósito: el límite máximo de
    etiquetas y la propia detección de duplicados/largo máximo son reglas
    de cada catálogo (varían de uno a otro), no de este campo genérico —
    viven en el componente Livewire que lo usa (ver
    App\Livewire\Catalogs\ComponentIndex::namesPreview()).
--}}
@props([
    'wireModel',
    'pendingModel',
    'label' => null,
    'help' => null,
    'placeholder' => null,
    'field' => null,
])

@php
    $field = $field ?? $wireModel;
    $inputId = \Illuminate\Support\Str::kebab($wireModel).'-tag-input';
@endphp

<div
    x-data="{
        tags: $wire.entangle('{{ $wireModel }}').live,
        pending: $wire.entangle('{{ $pendingModel }}'),
        commit() {
            const value = this.pending.trim();
            if (value !== '') {
                this.tags.push(value);
            }
            this.pending = '';
        },
        handleKeydown(event) {
            if (event.key === 'Enter' || event.key === ',') {
                event.preventDefault();
                this.commit();
            } else if (event.key === 'Backspace' && this.pending === '' && this.tags.length > 0) {
                this.tags.pop();
            }
        },
        handlePaste(event) {
            const text = (event.clipboardData || window.clipboardData).getData('text');
            if (! text.includes(',') && ! text.includes('\n')) {
                return;
            }
            event.preventDefault();
            text.split(/[,\n]/).map((part) => part.trim()).filter((part) => part !== '').forEach((part) => this.tags.push(part));
            this.pending = '';
        },
        removeTag(index) {
            this.tags.splice(index, 1);
            $refs.input.focus();
        },
    }"
>
    @if ($label)
        <label for="{{ $inputId }}" class="field-label">{{ $label }}</label>
    @endif

    {{--
        Ajuste visual (franja vacía bajo la fila de etiquetas): `field-input`
        trae `py-3` pensado para una sola línea de texto — aquí hay chips
        que ya tienen su propia altura, así que ese padding de sobra queda
        como espacio vacío debajo de la última fila. `pb-1.5` y un
        `min-h` más bajo ganan sobre esos dos valores de `field-input`
        porque las utilidades de Tailwind (capa "utilities") siempre pesan
        más que una clase de componente (`@apply` en la capa "components"),
        sin importar el orden en que aparezcan en este atributo class.
    --}}
    <div
        class="field-input flex min-h-[2.75rem] flex-wrap items-center gap-2 pb-1.5"
        @click="$refs.input.focus()"
    >
        <template x-for="(tag, index) in tags" :key="index">
            <span class="badge bg-surface-muted text-text-primary">
                <span x-text="tag"></span>
                <button
                    type="button"
                    @click.stop="removeTag(index)"
                    :aria-label="'Quitar ' + tag"
                    class="rounded-sm text-text-secondary hover:text-status-error focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                >
                    <x-icon name="x" class="h-3 w-3" />
                </button>
            </span>
        </template>

        <input
            type="text"
            id="{{ $inputId }}"
            x-ref="input"
            x-model="pending"
            @keydown="handleKeydown($event)"
            @paste="handlePaste($event)"
            @blur="commit()"
            @if ($placeholder) placeholder="{{ $placeholder }}" @endif
            aria-describedby="{{ $field }}-error"
            class="min-w-[8rem] flex-1 border-0 bg-transparent p-0 text-base text-text-primary focus:outline-none focus:ring-0"
        >
    </div>

    @if ($help)
        <p class="field-help">{{ $help }}</p>
    @endif

    <x-field-error :field="$field" />
</div>
