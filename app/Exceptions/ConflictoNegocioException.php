<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Regla de negocio que impide la operación aunque los datos sean válidos
 * (sin disponibilidad, apartado o reservación duplicada, conflicto de horario…). Responde 409.
 */
class ConflictoNegocioException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
