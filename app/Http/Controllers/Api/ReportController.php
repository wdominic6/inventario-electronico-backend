<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\KardexRequest;
use App\Http\Requests\Reports\RotationRequest;
use App\Http\Resources\DashboardSummaryResource;
use App\Http\Resources\KardexResource;
use App\Http\Resources\RotationResource;
use App\Models\Producto;
use App\Services\ReportAnalyticsService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(
        protected ReportAnalyticsService $analyticsService
    ) {}

    /**
     * GET /api/reports/dashboard-summary
     */
    public function dashboardSummary(): DashboardSummaryResource
    {
        $activeSkus = Producto::query()->where('estado', 'activo')->count();
        $inventoryValue = (float) DB::table('stocks')
            ->join('productos', 'productos.id_producto', '=', 'stocks.id_producto')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'stocks.id_sucursal')
            ->where('productos.estado', 'activo')
            ->where('sucursales.estado', 'activa')
            ->selectRaw('COALESCE(SUM(stocks.cantidad * COALESCE(productos.costo_unitario, 0)), 0) AS total')
            ->value('total');

        $lowStockAlerts = $this->analyticsService->lowStockQuery()->count();
        $criticalStockoutAlerts = $this->analyticsService
            ->lowStockQuery(severity: 'critical')
            ->count();

        $monitoredStockPairs = DB::table('stock_minimos AS minimums')
            ->join('productos', 'productos.id_producto', '=', 'minimums.id_producto')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'minimums.id_sucursal')
            ->where('productos.estado', 'activo')
            ->where('sucursales.estado', 'activa')
            ->count();

        $stockHealthRate = $monitoredStockPairs > 0
            ? round((max(0, $monitoredStockPairs - $lowStockAlerts) / $monitoredStockPairs) * 100, 1)
            : 100.0;

        $valueByBranch = DB::table('sucursales')
            ->leftJoin('stocks', 'stocks.id_sucursal', '=', 'sucursales.id_sucursal')
            ->leftJoin('productos', function ($join): void {
                $join->on('productos.id_producto', '=', 'stocks.id_producto')
                    ->where('productos.estado', '=', 'activo');
            })
            ->where('sucursales.estado', 'activa')
            ->groupBy('sucursales.id_sucursal', 'sucursales.codigo', 'sucursales.nombre_sucursal')
            ->select([
                'sucursales.id_sucursal',
                'sucursales.codigo',
                'sucursales.nombre_sucursal',
            ])
            ->selectRaw('COALESCE(SUM(CASE WHEN productos.id_producto IS NOT NULL THEN stocks.cantidad ELSE 0 END), 0) AS total_units')
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN productos.id_producto IS NOT NULL THEN stocks.cantidad * COALESCE(productos.costo_unitario, 0) ELSE 0 END), 0), 2) AS inventory_value')
            ->orderByDesc('inventory_value')
            ->get()
            ->map(fn (object $row): array => [
                'branch_id' => (int) $row->id_sucursal,
                'branch_code' => $row->codigo,
                'branch_name' => $row->nombre_sucursal,
                'total_units' => (int) $row->total_units,
                'inventory_value' => (float) $row->inventory_value,
            ])
            ->values()
            ->all();

        $valueByCategory = DB::table('stocks')
            ->join('productos', 'productos.id_producto', '=', 'stocks.id_producto')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'stocks.id_sucursal')
            ->join('categorias', 'categorias.id_categoria', '=', 'productos.id_categoria')
            ->where('productos.estado', 'activo')
            ->where('sucursales.estado', 'activa')
            ->groupBy('categorias.id_categoria', 'categorias.nombre_categoria')
            ->select([
                'categorias.id_categoria',
                'categorias.nombre_categoria',
            ])
            ->selectRaw('COUNT(DISTINCT productos.id_producto) AS sku_count')
            ->selectRaw('ROUND(COALESCE(SUM(stocks.cantidad * COALESCE(productos.costo_unitario, 0)), 0), 2) AS inventory_value')
            ->orderByDesc('inventory_value')
            ->limit(8)
            ->get()
            ->map(fn (object $row): array => [
                'category_id' => (int) $row->id_categoria,
                'category_name' => $row->nombre_categoria,
                'sku_count' => (int) $row->sku_count,
                'inventory_value' => (float) $row->inventory_value,
            ])
            ->values()
            ->all();

        $today = now()->startOfDay();
        $week = now()->startOfWeek();

        return new DashboardSummaryResource([
            'active_skus' => $activeSkus,
            'inventory_value' => round($inventoryValue, 2),
            'low_stock_alerts' => $lowStockAlerts,
            'movements_today' => DB::table('movimientos_kardex')->where('fecha_hora', '>=', $today)->count(),
            'movements_this_week' => DB::table('movimientos_kardex')->where('fecha_hora', '>=', $week)->count(),
            'operational_branches' => DB::table('sucursales')->where('estado', 'activa')->count(),
            'critical_stockout_alerts' => $criticalStockoutAlerts,
            'monitored_stock_pairs' => $monitoredStockPairs,
            'stock_health_rate' => $stockHealthRate,
            'value_by_branch' => $valueByBranch,
            'value_by_category' => $valueByCategory,
        ]);
    }

    /**
     * GET /api/reports/rotation
     */
    public function rotation(RotationRequest $request): AnonymousResourceCollection
    {
        $dataset = $this->analyticsService->computeRotationDataset($request->validated());
        $rows = $dataset['rows'];

        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $sliced = $rows->slice(($currentPage - 1) * $perPage, $perPage)->values();

        $paginator = (new LengthAwarePaginator(
            $sliced,
            $rows->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url()]
        ))->withQueryString();

        return RotationResource::collection($paginator)->additional([
            'meta' => [
                'abc_summary' => $dataset['summary'],
            ],
        ]);
    }

    /**
     * GET /api/reports/kardex/{product}
     */
    public function kardex(KardexRequest $request, Producto $product): AnonymousResourceCollection
    {
        $query = $this->analyticsService->kardexQuery(
            $product->id_producto,
            $request->validated()
        );

        return KardexResource::collection(
            $query->paginate(min(max($request->integer('per_page', 15), 1), 100))->withQueryString()
        );
    }
}
