<?php

namespace App\Livewire\Catalogs;

use App\Models\Component;
use App\Rules\CaseAccentInsensitiveUnique;
use App\Services\CatalogDependencyChecker;
use App\Services\Catalog\CatalogDeletionChecker;
use App\Services\Catalog\CatalogDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component as LivewireComponent;

#[Layout('layouts.app')]
#[Title('Componentes')]
class ComponentIndex extends LivewireComponent
{
    /**
     * Ajuste del 15 de diciembre: cuántos componentes se pueden crear en
     * un solo envío del formulario de creación en lote. Un límite
     * arbitrario pero necesario — sin él, un pegado accidental de un
     * archivo completo de Excel (miles de filas) validaría/crearía cada
     * fila una por una en la misma petición.
     */
    public const MAX_BULK_NAMES = 30;

    public bool $showModal = false;

    public ?Component $editing = null;

    public string $name = '';

    /**
     * Modo creación únicamente (ver docs/manual-diseno.md,
     * <x-tag-input>): cada nombre confirmado como etiqueta. Editar sigue
     * usando $name, un campo de texto normal — un componente existente
     * siempre es uno solo, nunca varios a la vez.
     *
     * @var list<string>
     */
    public array $names = [];

    /**
     * Texto sin confirmar todavía en el campo de etiquetas. Se toma como
     * una etiqueta más al perder el foco, al pulsar coma/Enter, o — si
     * quedó algo pendiente sin ninguno de esos gestos — al Guardar.
     */
    public string $pendingName = '';

    public bool $is_active = true;

    public string $search = '';

    /**
     * Corrección tras pruebas manuales al punto 1: el interruptor
     * "Mostrar inactivos" se revierte — los inactivos ahora SIEMPRE
     * aparecen en esta lista (con su insignia de estado), para poder
     * editarlos o reactivarlos sin un paso extra. Vuelve el filtro de 3
     * estados que ya existía antes de ese cambio.
     */
    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?Component $deleting = null;

    /** @var list<string> */
    public array $deletionBlockers = [];

    public ?string $deletionSuggestion = null;

    public string $deletionError = '';

    public function openCreate(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'is_active']);
        $this->resetValidation();
        $this->is_active = true;
        $this->showModal = true;
    }

    public function openEdit(Component $component): void
    {
        $this->resetValidation();
        $this->editing = $component;
        $this->name = $component->name;
        $this->is_active = $component->is_active;
        $this->showModal = true;
    }

    /**
     * Cancelar, clic fuera de la tarjeta o Escape convergen aquí — nunca
     * deben dejar un error de una validación anterior visible la próxima
     * vez que se abra el modal (ver [[project-livewire4-gotchas]]).
     */
    public function closeModal(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'is_active']);
        $this->resetValidation();
        $this->showModal = false;
    }

    public function save(): void
    {
        if ($this->editing) {
            $data = $this->validate([
                'name' => ['required', 'string', 'max:255', (new CaseAccentInsensitiveUnique('components'))->ignore($this->editing)],
                'is_active' => ['boolean'],
            ]);

            $this->editing->update($data);
            session()->flash('status', 'Componente actualizado correctamente.');
            $this->showModal = false;

            return;
        }

        $this->saveBulk();
    }

    /**
     * Texto pendiente sin confirmar al momento de Guardar (ver
     * <x-tag-input>, punto 1 del ajuste) cuenta como una etiqueta más —
     * el usuario no debería perder un nombre solo por no haber pulsado
     * coma/Enter antes de Guardar.
     *
     * @return list<string>
     */
    private function namesIncludingPending(): array
    {
        $names = $this->names;

        if (trim($this->pendingName) !== '') {
            $names[] = $this->pendingName;
        }

        return $names;
    }

    private function normalizeBulkName(string $raw): string
    {
        return trim(preg_replace('/\s+/', ' ', trim($raw)));
    }

    /**
     * Fila por nombre para la vista previa en vivo: por qué se vería en
     * rojo (si aplica), listo para que la vista lo muestre tal cual.
     * También la usa save() para decidir si hay algo que bloquee la
     * creación — una sola fuente de verdad para "qué está mal", no dos
     * copias de la misma lógica (una para la vista, otra para guardar).
     *
     * @return list<array{value: string, problem: ?string}>
     */
    public function namesPreview(): array
    {
        $existing = Component::query()->get(['name', 'is_active'])
            ->keyBy(fn ($component) => CaseAccentInsensitiveUnique::normalizeForComparison($component->name));

        $seen = [];
        $rows = [];

        foreach ($this->namesIncludingPending() as $raw) {
            $value = $this->normalizeBulkName($raw);

            if ($value === '') {
                continue;
            }

            $normalized = CaseAccentInsensitiveUnique::normalizeForComparison($value);
            $problem = null;

            if (mb_strlen($value) > 255) {
                $problem = 'Supera el largo máximo de 255 caracteres.';
            } elseif (isset($seen[$normalized])) {
                $problem = 'Está repetido en la lista.';
            } elseif ($existing->has($normalized)) {
                $problem = $existing->get($normalized)->is_active
                    ? 'Ya existe en el catálogo.'
                    : 'Ya existe en el catálogo (inactivo).';
            }

            $seen[$normalized] = true;
            $rows[] = ['value' => $value, 'problem' => $problem];
        }

        return $rows;
    }

    private function saveBulk(): void
    {
        $this->resetErrorBag();

        $rows = $this->namesPreview();

        if ($rows === []) {
            $this->addError('names', 'Agrega al menos un nombre.');

            return;
        }

        if (count($rows) > self::MAX_BULK_NAMES) {
            $this->addError('names', 'Puedes crear como máximo '.self::MAX_BULK_NAMES.' componentes por envío (tienes '.count($rows).').');

            return;
        }

        if (collect($rows)->contains(fn ($row) => $row['problem'] !== null)) {
            $this->addError('names', 'Corrige los nombres marcados en rojo antes de guardar.');

            return;
        }

        $validNames = collect($rows)->pluck('value')->all();

        DB::transaction(function () use ($validNames) {
            foreach ($validNames as $validName) {
                Component::create(['name' => $validName, 'is_active' => $this->is_active]);
            }
        });

        $count = count($validNames);
        session()->flash('status', $count === 1 ? '1 componente creado.' : "{$count} componentes creados.");

        $this->showModal = false;
        $this->reset(['name', 'names', 'pendingName']);
    }

    public function toggleActive(Component $component): void
    {
        $this->deactivationError = '';

        if ($component->is_active && $this->blocksDeactivation($component)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $component->update(['is_active' => ! $component->is_active]);

        // Ajuste al punto 2: "Desactivar" también se dispara desde el
        // modal de borrado bloqueado (<x-catalog-delete-modal>) — si
        // de verdad desactivó, ese modal ya no tiene sentido abierto.
        $this->closeDeleteConfirmation();

        session()->flash('status', $component->is_active ? 'Componente activado.' : 'Componente desactivado.');
    }

    /**
     * Prioridad 4: desactivar un componente con subcomponentes o
     * actividades activos dependiendo de él dejaría esos registros
     * huérfanos de su padre vigente — se bloquea, con el detalle de
     * cuántos y de qué tipo, no un mensaje genérico. Ver
     * CatalogDependencyChecker.
     */
    private function blocksDeactivation(Component $component): bool
    {
        $subcomponentCount = CatalogDependencyChecker::activeSubcomponentCount($component);
        $activityCount = CatalogDependencyChecker::activeActivityCountForComponent($component);

        if ($subcomponentCount === 0 && $activityCount === 0) {
            return false;
        }

        $parts = [];

        if ($subcomponentCount > 0) {
            $parts[] = $subcomponentCount === 1 ? '1 subcomponente activo' : "{$subcomponentCount} subcomponentes activos";
        }

        if ($activityCount > 0) {
            $parts[] = $activityCount === 1 ? '1 actividad activa' : "{$activityCount} actividades activas";
        }

        $this->deactivationError = 'No se puede desactivar este componente: tiene '.implode(' y ', $parts).'. Desactívalos primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: la comprobación de dependencias ya no se hace
     * al pintar la lista (sería una consulta por fila) — se hace aquí,
     * justo al abrir el modal, con datos frescos. La regla es más
     * estricta que blocksDeactivation() de arriba — cuenta CUALQUIER
     * subcomponente/actividad, activo o no.
     */
    public function openDeleteConfirmation(Component $component): void
    {
        Gate::authorize('delete', $component);

        $this->deleting = $component;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForComponent($component);
        $this->deletionSuggestion = CatalogDeletionChecker::deactivationSuggestionForComponent();
        $this->deletionError = '';
    }

    public function closeDeleteConfirmation(): void
    {
        $this->reset(['deleting', 'deletionBlockers', 'deletionSuggestion', 'deletionError']);
    }

    /**
     * Punto 2: borrado real (físico), exclusivo de Administrador.
     * CatalogDeletionService vuelve a comprobar dentro de una
     * transacción con bloqueo antes de borrar de verdad, por si algo
     * cambió desde que se abrió el modal (condición de carrera).
     */
    public function deleteComponent(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteComponent($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Componente eliminado correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero": el registro recién creado
        // debe verse de inmediato sin tener que buscarlo alfabéticamente —
        // created_at desc con id desc como desempate estable. Ningún
        // selector/desplegable usa esta consulta (solo alimenta la tabla),
        // así que este cambio no toca ningún <select> de la aplicación.
        $components = Component::orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->get();

        return view('livewire.catalogs.component-index', [
            'components' => $components,
            // Solo tiene sentido calcularlo en modo creación (editar sigue
            // siendo un campo de texto normal, sin vista previa) — evita la
            // consulta a Component::query() en cada render del modal de edición.
            'namesPreview' => ($this->showModal && ! $this->editing) ? $this->namesPreview() : [],
        ]);
    }
}
