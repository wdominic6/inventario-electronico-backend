<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockAvailabilityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->resource['product']['id'],
            'sku' => $this->resource['product']['sku'],
            'barcode' => $this->resource['product']['barcode'],
            'name' => $this->resource['product']['name'],
            'brand' => $this->resource['product']['brand'],
            'model' => $this->resource['product']['model'],
            'unit' => $this->resource['product']['unit'],
            'min_stock' => (int) $this->resource['product']['min_stock'],
            'package_type' => $this->resource['product']['package_type'],
            'voltage' => $this->resource['product']['voltage'],
            'tolerance' => $this->resource['product']['tolerance'],
            'category' => $this->resource['product']['category'],
            'total_stock' => (int) $this->resource['total_stock'],
            'branches' => $this->resource['branches'],
        ];
    }
}
