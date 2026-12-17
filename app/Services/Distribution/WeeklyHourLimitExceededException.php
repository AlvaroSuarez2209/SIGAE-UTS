<?php

namespace App\Services\Distribution;

use RuntimeException;

/**
 * Señal interna de AssignmentForm::checkWeeklyLimitOrFail() para abortar la
 * transacción (DB::transaction hace rollback automático ante cualquier
 * excepción) y mostrar el mensaje como error del formulario, en vez de
 * dejar que la excepción se propague como un error 500.
 */
class WeeklyHourLimitExceededException extends RuntimeException {}
