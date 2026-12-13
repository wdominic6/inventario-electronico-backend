<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\KardexRequest;
use App\Http\Requests\Reports\LowStockRequest;
use App\Http\Requests\Reports\RotationRequest;
use App\Models\Producto;
use App\Services\ReportAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function __construct(
        protected ReportAnalyticsService $analyticsService
    ) {}

    /**
     * GET /api/reports/export/inventory
     */
    public function inventory(Request $request): StreamedResponse
    {
        $query = DB::table('stocks')
            ->join('productos', 'productos.id_producto', '=', 'stocks.id_producto')
            ->join('sucursales', 'sucursales.id_sucursal', '=', 'stocks.id_sucursal')
            ->join('ubicaciones', function ($join): void {
                $join->on('ubicaciones.id_ubicacion', '=', 'stocks.id_ubicacion')
                    ->on('ubicaciones.id_sucursal', '=', 'stocks.id_sucursal');
            })
            ->leftJoin('categorias', 'categorias.id_categoria', '=', 'productos.id_categoria')
            ->leftJoin('stock_minimos', function ($join): void {
                $join->on('stock_minimos.id_producto', '=', 'stocks.id_producto')
                    ->on('stock_minimos.id_sucursal', '=', 'stocks.id_sucursal');
            })
            ->where('productos.estado', 'activo')
            ->where('sucursales.estado', 'activa')
            ->select([
                'productos.codigo AS sku',
                'productos.codigo_barras AS barcode',
                'productos.nombre AS product_name',
                'categorias.nombre_categoria AS category_name',
                'productos.marca AS brand',
                'productos.modelo AS model',
                'productos.encapsulado AS package_type',
                'productos.voltaje_operacion AS voltage',
                'sucursales.nombre_sucursal AS branch_name',
                'ubicaciones.codigo AS location_code',
                'ubicaciones.estante AS shelf',
                'ubicaciones.nivel AS level',
                'ubicaciones.casillero AS bin',
                'stocks.cantidad AS current_stock',
                DB::raw('COALESCE(stock_minimos.stock_minimo, productos.stock_minimo, 0) AS min_stock'),
                DB::raw('COALESCE(productos.costo_unitario, 0) AS unit_cost'),
                DB::raw('ROUND(stocks.cantidad * COALESCE(productos.costo_unitario, 0), 2) AS stock_value'),
            ])
            ->orderBy('sucursales.nombre_sucursal')
            ->orderBy('productos.nombre');

        if ($request->filled('branch_id')) {
            $query->where('stocks.id_sucursal', $request->integer('branch_id'));
        }
        if ($request->filled('category_id')) {
            $query->where('productos.id_categoria', $request->integer('category_id'));
        }
        if ($request->filled('package_type')) {
            $query->where('productos.encapsulado', 'like', '%'.$request->string('package_type')->toString().'%');
        }
        if ($request->filled('voltage')) {
            $query->where('productos.voltaje_operacion', 'like', '%'.$request->string('voltage')->toString().'%');
        }
        if ($request->boolean('only_available')) {
            $query->where('stocks.cantidad', '>', 0);
        }
        if ($request->filled('q')) {
            $search = $request->string('q')->toString();
            $query->where(function ($sub) use ($search): void {
                $sub->where('productos.codigo', 'like', "%{$search}%")
                    ->orWhere('productos.codigo_barras', 'like', "%{$search}%")
                    ->orWhere('productos.nombre', 'like', "%{$search}%")
                    ->orWhere('productos.marca', 'like', "%{$search}%")
                    ->orWhere('productos.modelo', 'like', "%{$search}%");
            });
        }

        $headers = [
            'SKU',
            'Código de Barras',
            'Componente',
            'Categoría',
            'Marca',
            'Modelo',
            'Encapsulado',
            'Voltaje',
            'Sucursal',
            'Ubicación',
            'Stock Actual',
            'Stock Mínimo',
            'Costo Unitario (S/)',
            'Valorización (S/)',
        ];

        $rows = $query->get()->map(function (object $row): array {
            $location = trim(
                ($row->location_code ? $row->location_code.' · ' : '')
                ."Est. {$row->shelf} Niv. {$row->level} Cas. {$row->bin}"
            );

            return [
                $row->sku,
                $row->barcode ?? '',
                $row->product_name,
                $row->category_name ?? '',
                $row->brand ?? '',
                $row->model ?? '',
                $row->package_type ?? '',
                $row->voltage ?? '',
                $row->branch_name,
                $location,
                (int) $row->current_stock,
                (int) $row->min_stock,
                number_format((float) $row->unit_cost, 2, '.', ''),
                number_format((float) $row->stock_value, 2, '.', ''),
            ];
        });

        return $this->streamCsv('inventario_sucursal_'.now()->format('Ymd_His').'.csv', $headers, $rows);
    }

    /**
     * GET /api/reports/export/alerts
     */
    public function alerts(LowStockRequest $request): StreamedResponse
    {
        $query = $this->analyticsService->lowStockQuery(
            branchId: $request->filled('branch_id') ? $request->integer('branch_id') : null,
            severity: $request->filled('severity') ? $request->string('severity')->toString() : null,
        );

        $headers = [
            'Severidad',
            'SKU',
            'Componente',
            'Sucursal',
            'Stock Actual',
            'Stock Mínimo',
            'Déficit a Reponer',
        ];

        $rows = $query
            ->orderByRaw('CASE WHEN COALESCE(stock_totals.total_stock, 0) = 0 THEN 0 ELSE 1 END ASC')
            ->orderByRaw('(minimums.stock_minimo - COALESCE(stock_totals.total_stock, 0)) DESC')
            ->get()
            ->map(function (object $row): array {
                $current = (int) $row->stock_actual;
                $min = (int) $row->stock_minimo;

                return [
                    $current === 0 ? 'CRÍTICO (Agotado)' : 'ADVERTENCIA (Bajo)',
                    $row->codigo,
                    $row->nombre,
                    $row->nombre_sucursal,
                    $current,
                    $min,
                    max(0, $min - $current),
                ];
            });

        return $this->streamCsv('alertas_stock_'.now()->format('Ymd_His').'.csv', $headers, $rows);
    }

    /**
     * GET /api/reports/export/kardex/{product}
     */
    public function kardex(KardexRequest $request, Producto $product): StreamedResponse
    {
        $headers = [
            'Fecha y Hora',
            'SKU',
            'Componente',
            'Tipo de Movimiento',
            'Factor',
            'Cantidad',
            'Stock Anterior',
            'Stock Resultante',
            'Sucursal',
            'Ubicación',
            'Usuario',
            'Observación',
        ];

        $rows = $this->analyticsService
            ->kardexQuery($product->id_producto, $request->validated())
            ->get()
            ->map(fn (object $row): array => [
                (string) $row->fecha_hora,
                $product->codigo,
                $product->nombre,
                $row->nombre_tipo,
                (int) $row->factor > 0 ? '+1 (Ingreso)' : '-1 (Salida)',
                (int) $row->cantidad,
                (int) $row->stock_anterior,
                (int) $row->stock_resultante,
                $row->nombre_sucursal,
                "Est. {$row->estante} Niv. {$row->nivel} Cas. {$row->casillero}",
                trim("{$row->nombre_usuario} {$row->apellido_usuario}"),
                $row->observacion ?? '',
            ]);

        return $this->streamCsv("kardex_{$product->codigo}_".now()->format('Ymd_His').'.csv', $headers, $rows);
    }

    /**
     * GET /api/reports/export/rotation
     */
    public function rotation(RotationRequest $request): StreamedResponse
    {
        $dataset = $this->analyticsService->computeRotationDataset($request->validated());

        $headers = [
            'Ranking',
            'Clase ABC',
            'SKU',
            'Componente',
            'Categoría',
            'N.º Operaciones',
            'Unidades Movilizadas',
            'Costo Unitario (S/)',
            'Valor Movilizado (S/)',
            '% Participación',
            '% Acumulado',
            'Política de Control',
        ];

        $rows = $dataset['rows']->map(fn (object $row): array => [
            (int) $row->rank,
            $row->abc_class,
            $row->codigo,
            $row->nombre,
            $row->nombre_categoria ?? 'Sin categoría',
            (int) $row->movement_count,
            (int) $row->quantity_moved,
            number_format((float) $row->unit_cost, 2, '.', ''),
            number_format((float) $row->total_value, 2, '.', ''),
            number_format((float) $row->share_percent, 1, '.', ''),
            number_format((float) $row->cumulative_percent, 1, '.', ''),
            $row->control_policy,
        ]);

        return $this->streamCsv('rotacion_abc_'.now()->format('Ymd_His').'.csv', $headers, $rows);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<int, array<int, scalar|null>>  $rows
     */
    private function streamCsv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // BOM UTF-8 para compatibilidad directa con Microsoft Excel en español
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, array_map($this->sanitizeCsvCell(...), $headers));

            foreach ($rows as $row) {
                fputcsv($handle, array_map($this->sanitizeCsvCell(...), $row));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    private function sanitizeCsvCell(mixed $value): string|int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $text = (string) ($value ?? '');
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }
}
