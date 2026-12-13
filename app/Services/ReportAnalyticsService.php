<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportAnalyticsService
{
    /**
     * Construye el conjunto completo de rotación y clasificación ABC sobre el universo filtrado.
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: Collection<int, object>, summary: array<string, mixed>}
     */
    public function computeRotationDataset(array $filters): array
    {
        [$from, $to] = $this->dateRange($filters);
        $criterion = ($filters['criterion'] ?? 'value') === 'quantity' ? 'quantity' : 'value';

        $query = DB::table('movimientos_kardex')
            ->join('productos', 'productos.id_producto', '=', 'movimientos_kardex.id_producto')
            ->join('tipos_movimiento', 'tipos_movimiento.id_tipo_movimiento', '=', 'movimientos_kardex.id_tipo_movimiento')
            ->leftJoin('categorias', 'categorias.id_categoria', '=', 'productos.id_categoria')
            ->where('productos.estado', 'activo')
            ->whereBetween('movimientos_kardex.fecha_hora', [$from, $to])
            ->select([
                'productos.id_producto',
                'productos.codigo',
                'productos.nombre',
                'categorias.nombre_categoria',
            ])
            ->selectRaw('MAX(COALESCE(productos.costo_unitario, 0)) AS unit_cost')
            ->selectRaw('COUNT(*) AS movement_count')
            ->selectRaw('SUM(movimientos_kardex.cantidad) AS quantity_moved')
            ->selectRaw('ROUND(SUM(movimientos_kardex.cantidad * COALESCE(productos.costo_unitario, 0)), 2) AS total_value')
            ->groupBy('productos.id_producto', 'productos.codigo', 'productos.nombre', 'categorias.nombre_categoria');

        if (! empty($filters['branch_id'])) {
            $query->where('movimientos_kardex.id_sucursal', (int) $filters['branch_id']);
        } else {
            // En consolidado global, cada traslado genera 2 filas (Saliente y Entrante);
            // se excluye Traslado Entrante para no duplicar movement_count ni quantity_moved.
            $query->where('tipos_movimiento.nombre_tipo', '!=', 'Traslado Entrante');
        }

        $rawRows = $query->get();

        $sorted = $rawRows->sort(function (object $a, object $b) use ($criterion): int {
            $primaryA = $criterion === 'value' ? (float) $a->total_value : (float) $a->quantity_moved;
            $primaryB = $criterion === 'value' ? (float) $b->total_value : (float) $b->quantity_moved;
            if ($primaryA !== $primaryB) {
                return $primaryB <=> $primaryA;
            }

            $secondaryA = $criterion === 'value' ? (float) $a->quantity_moved : (float) $a->total_value;
            $secondaryB = $criterion === 'value' ? (float) $b->quantity_moved : (float) $b->total_value;
            if ($secondaryA !== $secondaryB) {
                return $secondaryB <=> $secondaryA;
            }

            return strcmp((string) $a->nombre, (string) $b->nombre);
        })->values();

        $totalValue = round((float) $sorted->sum(fn (object $r): float => (float) $r->total_value), 2);
        $totalQuantity = (int) $sorted->sum(fn (object $r): int => (int) $r->quantity_moved);
        $totalMetric = $criterion === 'value' ? $totalValue : (float) $totalQuantity;

        $cumulative = 0.0;
        $classACount = 0;
        $classBCount = 0;
        $classCCount = 0;
        $classAValue = 0.0;

        $enriched = $sorted->map(function (object $row, int $index) use (
            $criterion,
            $totalMetric,
            &$cumulative,
            &$classACount,
            &$classBCount,
            &$classCCount,
            &$classAValue
        ): object {
            $qty = (int) $row->quantity_moved;
            $val = round((float) $row->total_value, 2);
            $metric = $criterion === 'value' ? $val : (float) $qty;
            $share = $totalMetric > 0.0 ? ($metric / $totalMetric) * 100.0 : 0.0;
            $previousCumulative = $cumulative;
            $cumulative = min(100.0, $cumulative + $share);

            if ($metric > 0.0 && $totalMetric > 0.0 && $previousCumulative < 80.0) {
                $abcClass = 'A';
                $policy = 'Control estricto y revisión continua';
                $classACount++;
                $classAValue += $val;
            } elseif ($metric > 0.0 && $totalMetric > 0.0 && $previousCumulative < 95.0) {
                $abcClass = 'B';
                $policy = 'Control moderado y revisión periódica';
                $classBCount++;
            } else {
                $abcClass = 'C';
                $policy = 'Control simplificado y reposición por lotes';
                $classCCount++;
            }

            $row->rank = $index + 1;
            $row->unit_cost = round((float) $row->unit_cost, 2);
            $row->total_value = $val;
            $row->quantity_moved = $qty;
            $row->movement_count = (int) $row->movement_count;
            $row->share_percent = round($share, 1);
            $row->cumulative_percent = round($cumulative, 1);
            $row->abc_class = $abcClass;
            $row->control_policy = $policy;

            return $row;
        });

        $classAValueShare = $totalValue > 0.0 ? round(($classAValue / $totalValue) * 100.0, 1) : 0.0;

        $paretoTop = $enriched->take(12)->map(fn (object $r): array => [
            'product_id' => (int) $r->id_producto,
            'rank' => $r->rank,
            'sku' => $r->codigo,
            'name' => $r->nombre,
            'abc_class' => $r->abc_class,
            'total_value' => $r->total_value,
            'quantity_moved' => $r->quantity_moved,
            'share_percent' => $r->share_percent,
            'cumulative_percent' => $r->cumulative_percent,
        ])->values()->all();

        return [
            'rows' => $enriched,
            'summary' => [
                'criterion' => $criterion,
                'total_products' => $enriched->count(),
                'total_quantity' => $totalQuantity,
                'total_value' => $totalValue,
                'class_a_count' => $classACount,
                'class_b_count' => $classBCount,
                'class_c_count' => $classCCount,
                'class_a_value_share' => $classAValueShare,
                'pareto_top' => $paretoTop,
            ],
        ];
    }

    /**
     * Consulta reutilizable de alertas de bajo stock con sucursales y productos activos.
     */
    public function lowStockQuery(?int $branchId = null, ?string $severity = null): Builder
    {
        $stockTotals = DB::table('stocks')
            ->select('id_producto', 'id_sucursal', DB::raw('SUM(cantidad) AS total_stock'))
            ->groupBy('id_producto', 'id_sucursal');

        $query = DB::table('stock_minimos AS minimums')
            ->join('productos', 'productos.id_producto', '=', 'minimums.id_producto')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'minimums.id_sucursal')
            ->leftJoinSub($stockTotals, 'stock_totals', function ($join): void {
                $join->on('stock_totals.id_producto', '=', 'minimums.id_producto')
                    ->on('stock_totals.id_sucursal', '=', 'minimums.id_sucursal');
            })
            ->where('productos.estado', 'activo')
            ->where('sucursales.estado', 'activa')
            ->whereRaw('COALESCE(stock_totals.total_stock, 0) <= minimums.stock_minimo')
            ->select([
                'productos.id_producto',
                'productos.codigo',
                'productos.nombre',
                'minimums.id_sucursal',
                'sucursales.nombre_sucursal',
                'minimums.stock_minimo',
                DB::raw('COALESCE(stock_totals.total_stock, 0) AS stock_actual'),
            ]);

        if ($branchId !== null) {
            $query->where('minimums.id_sucursal', $branchId);
        }

        if ($severity !== null) {
            $query->whereRaw(
                $severity === 'critical'
                    ? 'COALESCE(stock_totals.total_stock, 0) = 0'
                    : 'COALESCE(stock_totals.total_stock, 0) > 0'
            );
        }

        return $query;
    }

    /**
     * Consulta cronológica de Kardex por producto y filtros.
     *
     * @param  array<string, mixed>  $filters
     */
    public function kardexQuery(int $productId, array $filters = []): Builder
    {
        $query = DB::table('movimientos_kardex')
            ->join('tipos_movimiento', 'tipos_movimiento.id_tipo_movimiento', '=', 'movimientos_kardex.id_tipo_movimiento')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'movimientos_kardex.id_sucursal')
            ->join('ubicaciones', function ($join): void {
                $join->on('ubicaciones.id_ubicacion', '=', 'movimientos_kardex.id_ubicacion')
                    ->on('ubicaciones.id_sucursal', '=', 'movimientos_kardex.id_sucursal');
            })
            ->join('usuarios', 'usuarios.id_usuario', '=', 'movimientos_kardex.id_usuario')
            ->where('movimientos_kardex.id_producto', $productId)
            ->select([
                'movimientos_kardex.id_movimiento_kardex',
                'tipos_movimiento.nombre_tipo',
                'tipos_movimiento.factor',
                'movimientos_kardex.cantidad',
                'movimientos_kardex.stock_anterior',
                'movimientos_kardex.stock_resultante',
                'movimientos_kardex.id_sucursal',
                'sucursales.nombre_sucursal',
                'movimientos_kardex.id_ubicacion',
                'ubicaciones.estante',
                'ubicaciones.nivel',
                'ubicaciones.casillero',
                'movimientos_kardex.id_usuario',
                'usuarios.nombre AS nombre_usuario',
                'usuarios.apellido AS apellido_usuario',
                'movimientos_kardex.observacion',
                'movimientos_kardex.fecha_hora',
            ])
            ->orderByDesc('movimientos_kardex.fecha_hora');

        if (! empty($filters['branch_id'])) {
            $query->where('movimientos_kardex.id_sucursal', (int) $filters['branch_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('movimientos_kardex.fecha_hora', '>=', Carbon::parse((string) $filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('movimientos_kardex.fecha_hora', '<=', Carbon::parse((string) $filters['date_to'])->endOfDay());
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{Carbon, Carbon}
     */
    private function dateRange(array $filters): array
    {
        return [
            ! empty($filters['date_from'])
                ? Carbon::parse((string) $filters['date_from'])->startOfDay()
                : now()->subDays(30)->startOfDay(),
            ! empty($filters['date_to'])
                ? Carbon::parse((string) $filters['date_to'])->endOfDay()
                : now()->endOfDay(),
        ];
    }
}
