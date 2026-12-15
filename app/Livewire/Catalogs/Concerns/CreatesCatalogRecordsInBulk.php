<?php

namespace App\Livewire\Catalogs\Concerns;

use App\Rules\CaseAccentInsensitiveUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ajuste del 15 de diciembre: lógica compartida por los catálogos que
 * admiten creación en lote con <x-tag-input> (Componentes, Programas,
 * Compromisos transversales, Subcomponentes, Actividades). Cada clase
 * sigue escribiendo su propio saveBulk() — los campos extra a guardar
 * (component_id, subcomponent_id, is_mandatory...) y el mensaje de
 * éxito varían de un catálogo a otro — pero la parte que hay que
 * acertar igual en los 5 (normalizar, detectar duplicados dentro de la
 * lista y contra lo ya existente —activo o inactivo, mismo criterio
 * sin tildes/mayúsculas que CaseAccentInsensitiveUnique— y el límite
 * por envío) vive una sola vez aquí.
 */
trait CreatesCatalogRecordsInBulk
{
    public const MAX_BULK_NAMES = 30;

    /**
     * Modo creación únicamente: cada nombre confirmado como etiqueta.
     * Editar sigue usando $name, un campo de texto normal — un registro
     * existente siempre es uno solo, nunca varios a la vez.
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

    /**
     * Tabla donde buscar duplicados ya existentes (incluidos inactivos).
     */
    abstract protected function bulkTable(): string;

    /**
     * Sustantivo en plural para los mensajes de la vista previa y del
     * límite por envío ("componentes", "subcomponentes", "actividades"...).
     */
    abstract protected function bulkNounPlural(): string;

    /**
     * Columnas que acotan la búsqueda de duplicados existentes (p. ej.
     * Subcomponente busca solo dentro del mismo component_id). Vacío =
     * sin acotar (Componentes, Programas, Compromisos transversales).
     *
     * @return array<string, mixed>
     */
    protected function bulkScope(): array
    {
        return [];
    }

    /** @return list<string> */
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
     * También la usa saveBulk() para decidir si hay algo que bloquee la
     * creación — una sola fuente de verdad para "qué está mal", no dos
     * copias de la misma lógica (una para la vista, otra para guardar).
     *
     * @return list<array{value: string, problem: ?string}>
     */
    public function namesPreview(): array
    {
        $query = DB::table($this->bulkTable())->select(['name', 'is_active']);

        foreach ($this->bulkScope() as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        $existing = $query->get()
            ->keyBy(fn ($row) => CaseAccentInsensitiveUnique::normalizeForComparison($row->name));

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

    /**
     * Valida y, si todo está en orden, entrega la lista final de nombres
     * ya normalizados y únicos, lista para crear. Si algo falla, deja el
     * motivo en el campo `names` del error bag (igual que $this->validate())
     * y devuelve null — el llamador no debe crear nada en ese caso.
     *
     * @return list<string>|null
     */
    private function validatedBulkNames(): ?array
    {
        $rows = $this->namesPreview();

        if ($rows === []) {
            $this->addError('names', 'Agrega al menos un nombre.');

            return null;
        }

        if (count($rows) > self::MAX_BULK_NAMES) {
            $this->addError('names', 'Puedes crear como máximo '.self::MAX_BULK_NAMES.' '.$this->bulkNounPlural().' por envío (tienes '.count($rows).').');

            return null;
        }

        if (collect($rows)->contains(fn ($row) => $row['problem'] !== null)) {
            $this->addError('names', 'Corrige los nombres marcados en rojo antes de guardar.');

            return null;
        }

        return collect($rows)->pluck('value')->all();
    }

    private function resetBulkNameFields(): void
    {
        $this->reset(['names', 'pendingName']);
    }

    /**
     * Valida sin detener la ejecución: si falla, deja sus mensajes en el
     * error bag (igual que $this->validate()) y devuelve false en vez de
     * lanzar la excepción. Así, en Subcomponentes/Actividades, un campo
     * compartido inválido (p. ej. "Componente" sin elegir) se reporta
     * junto con los problemas de `names` en el mismo intento de Guardar,
     * en vez de que el primer validate() corte la ejecución y oculte el
     * resto.
     *
     * @param  array<string, mixed>  $rules
     */
    private function validateWithoutThrowing(array $rules): bool
    {
        try {
            $this->validate($rules);

            return true;
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->toArray() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return false;
        }
    }
}
