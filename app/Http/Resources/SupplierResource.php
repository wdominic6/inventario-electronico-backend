<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id_proveedor,
            'name' => $this->razon_social,
            'ruc' => $this->ruc,
            'contact_name' => $this->contacto,
            'phone' => $this->telefono,
            'email' => $this->email,
            'address' => $this->direccion,
            'is_active' => $this->estado === 'activo',
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
