<?php

namespace App\Http\Requests\Client;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/client/pagos · solicitud de pago.
 * El usuario, el estado, la fecha y el número de transacción NO son datos de entrada (prohibited):
 * los asigna el servidor. El monto solo se acepta como verificación: debe coincidir con el total del pedido.
 */
class PagoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pedido_id' => ['required', 'integer', 'min:1'],
            'metodo' => ['required', Rule::in(['tarjeta', 'paypal', 'transferencia'])],
            'monto' => ['nullable', 'numeric'],
            'clave_idempotencia' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],

            'tarjeta' => ['required_if:metodo,tarjeta', 'array'],
            'tarjeta.numero' => ['required_if:metodo,tarjeta', 'string', function ($atributo, $valor, $falla) {
                $n = preg_replace('/[\s-]/', '', (string) $valor);
                if (! preg_match('/^\d{13,19}$/', $n) || ! self::luhn($n)) {
                    $falla('El número de tarjeta no es válido.');
                }
            }],
            'tarjeta.titular' => ['required_if:metodo,tarjeta', 'string', 'min:3', 'max:80'],
            'tarjeta.vencimiento' => ['required_if:metodo,tarjeta', 'string', function ($atributo, $valor, $falla) {
                if (! preg_match('/^(0[1-9]|1[0-2])\/(\d{2})$/', (string) $valor, $m)) {
                    return $falla('El vencimiento debe tener el formato MM/AA.');
                }
                if (Carbon::createFromDate(2000 + (int) $m[2], (int) $m[1], 1)->endOfMonth()->isPast()) {
                    $falla('La tarjeta está vencida.');
                }
            }],
            'tarjeta.cvv' => ['required_if:metodo,tarjeta', 'string', 'regex:/^\d{3,4}$/'],

            'cuenta' => ['required_if:metodo,paypal', 'nullable', 'email', 'max:120'],

            'usuario_id' => ['prohibited'],
            'estado' => ['prohibited'],
            'numero_transaccion' => ['prohibited'],
            'fecha_pago' => ['prohibited'],
            'referencia' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'pedido_id.required' => 'Indica el pedido que vas a pagar.',
            'pedido_id.integer' => 'El pedido indicado no es válido.',
            'metodo.required' => 'Selecciona un método de pago.',
            'metodo.in' => 'El método de pago debe ser: tarjeta, paypal o transferencia.',
            'monto.numeric' => 'El monto debe ser numérico.',
            'clave_idempotencia.required' => 'Falta la clave única de la transacción.',
            'clave_idempotencia.min' => 'La clave única de la transacción es demasiado corta.',
            'clave_idempotencia.regex' => 'La clave única de la transacción tiene caracteres no permitidos.',
            'tarjeta.required_if' => 'Captura los datos de la tarjeta.',
            'tarjeta.numero.required_if' => 'Captura el número de tarjeta.',
            'tarjeta.titular.required_if' => 'Captura el nombre del titular.',
            'tarjeta.titular.min' => 'El nombre del titular es demasiado corto.',
            'tarjeta.vencimiento.required_if' => 'Captura el vencimiento (MM/AA).',
            'tarjeta.cvv.required_if' => 'Captura el código de seguridad (CVV).',
            'tarjeta.cvv.regex' => 'El CVV debe tener 3 o 4 dígitos.',
            'cuenta.required_if' => 'Captura el correo de tu cuenta PayPal.',
            'cuenta.email' => 'El correo de PayPal no es válido.',
            'usuario_id.prohibited' => 'No se permite enviar el usuario: se toma de tu sesión.',
            'estado.prohibited' => 'No se permite enviar el estado del pago: lo define la pasarela.',
            'numero_transaccion.prohibited' => 'No se permite enviar el número de transacción: lo genera la pasarela.',
            'fecha_pago.prohibited' => 'No se permite enviar la fecha de pago: la asigna el servidor.',
            'referencia.prohibited' => 'No se permite enviar la referencia: la genera la pasarela.',
        ];
    }

    /** Algoritmo de Luhn (verificación de número de tarjeta). */
    public static function luhn(string $numero): bool
    {
        $suma = 0;
        foreach (array_reverse(str_split($numero)) as $i => $d) {
            $d = (int) $d;
            if ($i % 2 === 1) {
                $d *= 2;
                $d = $d > 9 ? $d - 9 : $d;
            }
            $suma += $d;
        }

        return $suma % 10 === 0;
    }
}
