<?php

namespace App\Http\Requests\Reports;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RotationRequest extends FormRequest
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
            'date_from' => ['nullable', 'date', Rule::when($this->filled('date_to'), ['before_or_equal:date_to'])],
            'date_to' => ['nullable', 'date', Rule::when($this->filled('date_from'), ['after_or_equal:date_from'])],
            'branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'criterion' => ['nullable', 'string', 'in:value,quantity'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'branch_id.integer' => 'La sucursal seleccionada no es válida.',
            'branch_id.exists' => 'La sucursal seleccionada no existe.',
            'criterion.in' => 'El criterio de clasificación ABC debe ser value (valorizado) o quantity (volumen).',
            'date_from.date' => 'La fecha inicial debe tener un formato de fecha válido.',
            'date_from.before_or_equal' => 'La fecha inicial debe ser anterior o igual a la fecha final.',
            'date_to.date' => 'La fecha final debe tener un formato de fecha válido.',
            'date_to.after_or_equal' => 'La fecha final debe ser posterior o igual a la fecha inicial.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede ser mayor a 100.',
        ];
    }
}
