<?php

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupplierRequest extends FormRequest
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
        $supplierId = $this->route('supplier')?->id_proveedor ?? $this->route('supplier');

        return [
            'name' => ['required', 'string', 'max:150'],
            'ruc' => ['nullable', 'string', 'max:20', Rule::unique('proveedores', 'ruc')->ignore($supplierId, 'id_proveedor')],
            'contact_name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'La razón social del proveedor es obligatoria.',
            'name.max' => 'La razón social no puede superar los :max caracteres.',
            'ruc.unique' => 'Ya existe un proveedor registrado con ese RUC.',
            'ruc.max' => 'El RUC no puede superar los :max caracteres.',
            'email.email' => 'El correo electrónico del proveedor no tiene un formato válido.',
        ];
    }
}
