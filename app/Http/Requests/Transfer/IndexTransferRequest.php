<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class IndexTransferRequest extends FormRequest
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
            'status' => ['nullable', 'string', 'in:Pendiente,Aprobada,Rechazada,Cancelada'],
            'logistic_status' => ['nullable', 'string', 'in:Sin Despachar,En Transito,Recibida Parcial,Recibida Completa'],
            'source_branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'target_branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'search' => ['nullable', 'string', 'max:80'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'El estado administrativo seleccionado no es válido.',
            'logistic_status.in' => 'El estado logístico seleccionado no es válido.',
            'source_branch_id.exists' => 'La sucursal de origen indicada no existe.',
            'target_branch_id.exists' => 'La sucursal de destino indicada no existe.',
            'search.max' => 'La búsqueda no puede superar los :max caracteres.',
            'per_page.min' => 'El tamaño de página debe ser al menos 1.',
            'per_page.max' => 'El tamaño de página no puede superar :max registros.',
        ];
    }
}
