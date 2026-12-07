<?php

namespace App\Http\Requests\Client;

use App\Models\Apartado;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /api/v1/client/apartados. La fecha límite debe ser posterior a hoy y no pasar de 7 días. */
class ApartadoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'producto_id' => ['required', 'integer', Rule::exists('productos', 'id')->whereNull('deleted_at')],
            'cantidad' => ['required', 'integer', 'min:1', 'max:'.Apartado::MAX_PIEZAS],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:+'.Apartado::MAX_DIAS.' days'],
            'notas' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'producto_id.required' => 'Selecciona el producto que quieres apartar.',
            'producto_id.exists' => 'El producto indicado no existe o ya no está disponible.',
            'cantidad.required' => 'Indica la cantidad a apartar.',
            'cantidad.integer' => 'La cantidad debe ser un número entero.',
            'cantidad.min' => 'La cantidad debe ser al menos 1.',
            'cantidad.max' => 'Solo puedes apartar hasta '.Apartado::MAX_PIEZAS.' piezas por apartado.',
            'fecha_limite.required' => 'Indica la fecha límite del apartado.',
            'fecha_limite.date_format' => 'La fecha límite debe tener el formato AAAA-MM-DD.',
            'fecha_limite.after' => 'La fecha límite debe ser posterior a hoy.',
            'fecha_limite.before_or_equal' => 'La fecha límite no puede pasar de '.Apartado::MAX_DIAS.' días.',
            'notas.max' => 'Las notas no deben superar los 255 caracteres.',
        ];
    }
}
