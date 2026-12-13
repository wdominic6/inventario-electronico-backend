<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DashboardSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'active_skus' => (int) $this->resource['active_skus'],
            'inventory_value' => (float) $this->resource['inventory_value'],
            'low_stock_alerts' => (int) $this->resource['low_stock_alerts'],
            'movements_today' => (int) $this->resource['movements_today'],
            'movements_this_week' => (int) $this->resource['movements_this_week'],
            'operational_branches' => (int) $this->resource['operational_branches'],
            'critical_stockout_alerts' => (int) ($this->resource['critical_stockout_alerts'] ?? 0),
            'monitored_stock_pairs' => (int) ($this->resource['monitored_stock_pairs'] ?? 0),
            'stock_health_rate' => (float) ($this->resource['stock_health_rate'] ?? 100.0),
            'value_by_branch' => $this->resource['value_by_branch'] ?? [],
            'value_by_category' => $this->resource['value_by_category'] ?? [],
        ];
    }
}
