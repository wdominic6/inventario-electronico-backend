<?php

namespace App\Http\Requests\Stock;

use Illuminate\Foundation\Http\FormRequest;

class BranchStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('q')) {
            $updates['q'] = trim((string) $this->input('q'));
        }

        if ($this->has('only_available') && is_string($this->input('only_available'))) {
            $normalized = filter_var($this->input('only_available'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($normalized !== null) {
                $updates['only_available'] = $normalized;
            }
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'min:2', 'max:200'],
            'category_id' => ['nullable', 'integer', 'exists:categorias,id_categoria'],
            'package_type' => ['nullable', 'string', 'max:50'],
            'voltage' => ['nullable', 'string', 'max:50'],
            'location_id' => ['nullable', 'integer', 'exists:ubicaciones,id_ubicacion'],
            'shelf' => ['nullable', 'string', 'max:20'],
            'level' => ['nullable', 'string', 'max:20'],
            'bin' => ['nullable', 'string', 'max:20'],
            'only_available' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'q.min' => 'El criterio de búsqueda debe tener como mínimo 2 caracteres.',
            'q.max' => 'El criterio de búsqueda no puede exceder los 200 caracteres.',
            'category_id.integer' => 'La categoría seleccionada no es válida.',
            'category_id.exists' => 'La categoría seleccionada no existe.',
            'location_id.integer' => 'La ubicación seleccionada no es válida.',
            'location_id.exists' => 'La ubicación seleccionada no existe.',
            'only_available.boolean' => 'El filtro de disponibilidad debe ser verdadero o falso.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede ser mayor a 100.',
        ];
    }
}
