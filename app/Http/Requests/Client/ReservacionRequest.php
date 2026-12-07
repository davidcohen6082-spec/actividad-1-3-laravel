<?php

namespace App\Http\Requests\Client;

use App\Models\Reservacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** POST /api/v1/client/reservaciones: servicio activo, día hábil, horario permitido y datos obligatorios. */
class ReservacionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'servicio_id' => ['required', 'integer', Rule::exists('servicios', 'id')->where('activo', true)],
            'fecha' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:+'.Reservacion::MAX_DIAS.' days'],
            'hora' => ['required', 'string', Rule::in(Reservacion::HORARIOS)],
            'observaciones' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if (! $v->errors()->has('fecha') && $this->filled('fecha') && ! Reservacion::esDiaHabil(Carbon::parse($this->input('fecha')))) {
                $v->errors()->add('fecha', 'Solo se atiende de lunes a viernes. Elige un día hábil.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'servicio_id.required' => 'Selecciona el servicio que quieres reservar.',
            'servicio_id.exists' => 'El servicio indicado no existe o no está disponible.',
            'fecha.required' => 'Elige la fecha de la reservación.',
            'fecha.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'fecha.after' => 'La reservación debe ser a partir de mañana.',
            'fecha.before_or_equal' => 'Solo se puede reservar con '.Reservacion::MAX_DIAS.' días de anticipación como máximo.',
            'hora.required' => 'Elige el horario de la reservación.',
            'hora.in' => 'El horario debe ser uno de: '.implode(', ', Reservacion::HORARIOS).'.',
            'observaciones.max' => 'Los comentarios no deben superar los 255 caracteres.',
        ];
    }
}
