<?php

namespace App\Http\Requests\Reports;

use Illuminate\Foundation\Http\FormRequest;

class LowStockRequest extends FormRequest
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
            'branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'severity' => ['nullable', 'string', 'in:critical,warning'],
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
            'severity.in' => 'La severidad debe ser critical o warning.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede ser mayor a 100.',
        ];
    }
}
