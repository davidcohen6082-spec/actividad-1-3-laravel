<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/client/pedidos. El dueño del pedido NO es un campo de entrada: lo asigna el backend con el
 * usuario del token. Si el cliente manda usuario_id (o precios), validated() lo descarta.
 */
class PedidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->whereNull('deleted_at')],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            'observaciones' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'El pedido está vacío: agrega al menos un producto.',
            'items.array' => 'items debe ser una lista de productos.',
            'items.min' => 'El pedido está vacío: agrega al menos un producto.',
            'items.max' => 'Un pedido admite máximo 20 productos distintos.',
            'items.*.producto_id.required' => 'Indica el producto de cada renglón.',
            'items.*.producto_id.exists' => 'El producto indicado no existe o ya no está disponible.',
            'items.*.producto_id.distinct' => 'No repitas el mismo producto: aumenta su cantidad.',
            'items.*.cantidad.required' => 'Indica la cantidad de cada producto.',
            'items.*.cantidad.integer' => 'La cantidad debe ser un número entero.',
            'items.*.cantidad.min' => 'La cantidad debe ser al menos 1.',
            'items.*.cantidad.max' => 'La cantidad máxima por producto es 100.',
            'observaciones.max' => 'Las observaciones no deben superar los 255 caracteres.',
        ];
    }
}
