<?php

namespace App\Http\Requests\Communication;

use Illuminate\Foundation\Http\FormRequest;

class StoreCommunicationRequest extends FormRequest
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
            'target_role' => ['required', 'string', 'in:todos,admin,almacen,ventas'],
            'recipient_user_id' => ['nullable', 'integer', 'exists:usuarios,id_usuario'],
            'branch_id' => ['nullable', 'integer', 'exists:sucursales,id_sucursal'],
            'product_id' => ['nullable', 'integer', 'exists:productos,id_producto'],
            'category' => ['required', 'string', 'in:solicitud_stock,consulta_venta,coordinacion_traslado,aviso_general'],
            'priority' => ['required', 'string', 'in:normal,alta,urgente'],
            'subject' => ['required', 'string', 'max:150'],
            'content' => ['required', 'string', 'max:3000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_role.required' => 'Debe seleccionar el rol destino del mensaje.',
            'target_role.in' => 'El rol destino debe ser todos, admin, almacen o ventas.',
            'recipient_user_id.exists' => 'El usuario destinatario seleccionado no existe.',
            'branch_id.exists' => 'La sucursal asociada no existe.',
            'product_id.exists' => 'El producto asociado no existe.',
            'category.required' => 'Debe indicar la categoría del mensaje interno.',
            'category.in' => 'La categoría seleccionada no es válida.',
            'priority.required' => 'Debe indicar la prioridad del mensaje.',
            'priority.in' => 'La prioridad debe ser normal, alta o urgente.',
            'subject.required' => 'El asunto del mensaje es obligatorio.',
            'subject.max' => 'El asunto no puede superar los :max caracteres.',
            'content.required' => 'El contenido del mensaje es obligatorio.',
            'content.max' => 'El contenido del mensaje no puede superar los :max caracteres.',
        ];
    }
}
