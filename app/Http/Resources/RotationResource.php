<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RotationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'product_id' => (int) $this->id_producto,
            'sku' => $this->codigo,
            'name' => $this->nombre,
            'category' => $this->nombre_categoria,
            'movement_count' => (int) $this->movement_count,
            'quantity_moved' => (int) $this->quantity_moved,
            'rank' => isset($this->rank) ? (int) $this->rank : null,
            'unit_cost' => isset($this->unit_cost) ? (float) $this->unit_cost : 0.0,
            'total_value' => isset($this->total_value) ? (float) $this->total_value : 0.0,
            'share_percent' => isset($this->share_percent) ? (float) $this->share_percent : 0.0,
            'cumulative_percent' => isset($this->cumulative_percent) ? (float) $this->cumulative_percent : 0.0,
            'abc_class' => $this->abc_class ?? 'C',
            'control_policy' => $this->control_policy ?? 'Control simplificado y reposición por lotes',
        ];
    }
}
