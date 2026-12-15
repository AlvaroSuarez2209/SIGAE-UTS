{{--
    Ajuste de alineación: envuelve el botón (o grupo de botones, en
    Periodos) que cambia según el estado de la fila ("Activar"/
    "Desactivar", o "Archivar"+"Reabrir"/"Cerrar"/nada en Periodos) con
    un ancho mínimo fijo — igual en todas las filas, activas o
    inactivas — para que "Eliminar" (y "Editar", que va antes) nunca se
    desplace de posición horizontal entre filas.

    Ajustes del 15 de diciembre, prompt 3: con <x-icon-button> cada
    botón mide siempre 2.5rem (40px) sin importar la acción — ya no hay
    palabras de distinto largo que nivelar — así que el valor por
    defecto solo reserva un icono. Periodos sigue pasando un min-width
    mayor porque "Cerrado" muestra 2 iconos a la vez ("Archivar" +
    "Reabrir").
--}}
@props(['minWidth' => '2.5rem'])

<span class="inline-flex items-center justify-center gap-2" style="min-width: {{ $minWidth }}">
    {{ $slot }}
</span>
