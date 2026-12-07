<?php

namespace App\Http\Requests\Client;

use App\Models\Apartado;
use Illuminate\Foundation\Http\FormRequest;

/** POST /api/v1/client/sincronizar · datos temporales del visitante que se asocian a su cuenta al iniciar sesión. */
class SincronizarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'carrito' => ['sometimes', 'array', 'max:50'],
            'carrito.*.producto_id' => ['required', 'integer', 'min:1'],
            'carrito.*.cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            'favoritos' => ['sometimes', 'array', 'max:100'],
            'favoritos.*' => ['integer', 'min:1'],
            'apartados' => ['sometimes', 'array', 'max:'.Apartado::MAX_ACTIVOS],
            'apartados.*.producto_id' => ['required', 'integer', 'min:1'],
            'apartados.*.cantidad' => ['required', 'integer', 'min:1', 'max:'.Apartado::MAX_PIEZAS],
            'apartados.*.fecha_limite' => ['required', 'date_format:Y-m-d'],
            'apartados.*.notas' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'carrito.*.producto_id.required' => 'Cada artículo del carrito necesita su producto_id.',
            'carrito.*.cantidad.required' => 'Cada artículo del carrito necesita su cantidad.',
            'carrito.*.cantidad.min' => 'La cantidad debe ser al menos 1.',
            'apartados.*.fecha_limite.date_format' => 'La fecha límite debe tener el formato AAAA-MM-DD.',
        ];
    }
}
