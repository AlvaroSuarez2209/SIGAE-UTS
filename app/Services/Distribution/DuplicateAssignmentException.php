<?php

namespace App\Services\Distribution;

use RuntimeException;

/**
 * Señal interna de AssignmentForm::save() para abortar la transacción
 * cuando dos guardados simultáneos (p. ej. doble clic) pasan ambos la
 * comprobación previa de duplicado — la repite ya con el candado sobre la
 * fila del docente, para que solo uno de los dos termine creando la
 * asignación.
 */
class DuplicateAssignmentException extends RuntimeException {}
