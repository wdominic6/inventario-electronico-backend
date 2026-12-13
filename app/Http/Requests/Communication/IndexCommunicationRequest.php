<?php

namespace App\Http\Requests\Communication;

use Illuminate\Foundation\Http\FormRequest;

class IndexCommunicationRequest extends FormRequest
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
            'status' => ['nullable', 'string', 'in:abierto,en_proceso,resuelto'],
            'category' => ['nullable', 'string', 'in:solicitud_stock,consulta_venta,coordinacion_traslado,aviso_general'],
            'priority' => ['nullable', 'string', 'in:normal,alta,urgente'],
            'target_role' => ['nullable', 'string', 'in:todos,admin,almacen,ventas'],
            'branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'product_id' => ['nullable', 'integer', 'exists:productos,id_producto'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'El estado seleccionado no es válido (abierto, en_proceso o resuelto).',
            'category.in' => 'La categoría seleccionada no es válida.',
            'priority.in' => 'La prioridad seleccionada no es válida (normal, alta o urgente).',
            'target_role.in' => 'El rol destino seleccionado no es válido.',
            'branch_id.exists' => 'La sucursal indicada no existe.',
            'product_id.exists' => 'El producto indicado no existe.',
            'search.max' => 'El término de búsqueda no puede superar los :max caracteres.',
            'per_page.integer' => 'El tamaño de página debe ser un número entero.',
            'per_page.min' => 'El tamaño de página debe ser al menos 1.',
            'per_page.max' => 'El tamaño de página no puede superar :max registros.',
        ];
    }
}
