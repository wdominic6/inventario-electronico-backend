<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class ReceiveTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.detail_id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.received_quantity' => ['required_with:items', 'integer', 'min:0'],
            'items.*.target_location_id' => ['nullable', 'integer', 'exists:ubicaciones,id_ubicacion'],
            'items.*.difference_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.max' => 'Las observaciones no pueden superar los :max caracteres.',
            'items.array' => 'El formato de ítems a recibir no es válido.',
            'items.min' => 'Debe especificar al menos un ítem para confirmar recepción.',
            'items.*.detail_id.required_with' => 'El identificador de detalle es obligatorio.',
            'items.*.received_quantity.required_with' => 'Debe indicar la cantidad recibida para cada detalle.',
            'items.*.received_quantity.min' => 'La cantidad recibida no puede ser negativa.',
            'items.*.target_location_id.exists' => 'La ubicación física de destino seleccionada no existe.',
            'items.*.difference_reason.max' => 'El motivo de diferencia no puede superar los :max caracteres.',
        ];
    }
}
