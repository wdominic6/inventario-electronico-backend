<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class DispatchTransferRequest extends FormRequest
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
            'items.*.sent_quantity' => ['required_with:items', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.max' => 'Las observaciones no pueden superar los :max caracteres.',
            'items.array' => 'El formato de ítems a despachar no es válido.',
            'items.min' => 'Debe especificar al menos un ítem para despachar.',
            'items.*.detail_id.required_with' => 'El identificador de detalle es obligatorio.',
            'items.*.sent_quantity.required_with' => 'Debe indicar la cantidad enviada para cada detalle.',
            'items.*.sent_quantity.min' => 'La cantidad enviada debe ser mayor o igual a 1.',
        ];
    }
}
