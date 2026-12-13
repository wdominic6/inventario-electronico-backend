<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\LowStockRequest;
use App\Http\Resources\LowStockResource;
use App\Services\ReportAnalyticsService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlertController extends Controller
{
    public function __construct(
        protected ReportAnalyticsService $analyticsService
    ) {}

    /**
     * GET /api/alerts/low-stock
     */
    public function lowStock(LowStockRequest $request): AnonymousResourceCollection
    {
        $query = $this->analyticsService->lowStockQuery(
            branchId: $request->filled('branch_id') ? $request->integer('branch_id') : null,
            severity: $request->filled('severity') ? $request->string('severity')->toString() : null,
        );

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return LowStockResource::collection(
            $query
                ->orderByRaw('CASE WHEN COALESCE(stock_totals.total_stock, 0) = 0 THEN 0 ELSE 1 END ASC')
                ->orderByRaw('(minimums.stock_minimo - COALESCE(stock_totals.total_stock, 0)) DESC')
                ->orderByDesc('minimums.stock_minimo')
                ->paginate($perPage)
                ->withQueryString()
        );
    }
}
