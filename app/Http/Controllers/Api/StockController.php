<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Stock\BranchStockRequest;
use App\Http\Requests\Stock\SearchStockRequest;
use App\Http\Resources\StockAvailabilityResource;
use App\Http\Resources\StockSearchResource;
use App\Models\Producto;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class StockController extends Controller
{
    /**
     * GET /api/stock y GET /api/stock/search
     *
     * Retorna cada producto una sola vez, con el stock total y el desglose
     * por sucursal y ubicación.
     */
    public function buscarStock(SearchStockRequest $request): AnonymousResourceCollection
    {
        $query = Producto::query()
            ->with([
                'categoria',
                'fabricante',
                'unidad',
                'stocks.sucursal',
                'stocks.ubicacion',
            ])
            ->where('estado', 'activo');

        $this->applyTechnicalFilters($query, $request);

        $branchId = $request->filled('branch_id') ? $request->integer('branch_id') : null;
        $onlyAvailable = $request->boolean('only_available');

        if ($branchId !== null || $onlyAvailable) {
            $query->whereHas('stocks', function (Builder $stocks) use ($branchId, $onlyAvailable): void {
                if ($branchId !== null) {
                    $stocks->where('id_sucursal', $branchId);
                }

                if ($onlyAvailable) {
                    $stocks->where('cantidad', '>', 0);
                }

                $stocks->whereHas('sucursal', fn (Builder $branch) => $branch->where('estado', 'activa'));
            });
        }

        $perPage = $request->integer('per_page', 15);

        return StockSearchResource::collection(
            $query->orderBy('nombre')->paginate($perPage)->withQueryString()
        );
    }

    /**
     * GET /api/stock/availability/{product}
     *
     * Matriz de disponibilidad cruzada de un producto en todas las sucursales activas.
     */
    public function availability(Producto $product): StockAvailabilityResource
    {
        $product->load([
            'categoria',
            'fabricante',
            'unidad',
            'stocks.ubicacion',
        ]);

        $branches = Sucursal::query()
            ->where('estado', 'activa')
            ->orderBy('id_sucursal')
            ->get();

        $minimumsByBranch = DB::table('stock_minimos')
            ->where('id_producto', $product->id_producto)
            ->pluck('stock_minimo', 'id_sucursal');

        $stocksByBranch = $product->stocks->groupBy('id_sucursal');
        $totalStock = 0;

        $branchMatrix = $branches->map(function (Sucursal $branch) use ($stocksByBranch, $minimumsByBranch, $product, &$totalStock): array {
            $branchStocks = $stocksByBranch->get($branch->id_sucursal, collect());
            $branchTotal = (int) $branchStocks->sum('cantidad');
            $totalStock += $branchTotal;

            $minStock = (int) ($minimumsByBranch[$branch->id_sucursal] ?? $product->stock_minimo ?? 0);

            $status = match (true) {
                $branchTotal <= 0 => 'out_of_stock',
                $branchTotal <= $minStock => 'low_stock',
                default => 'ok',
            };

            return [
                'branch_id' => $branch->id_sucursal,
                'branch_code' => $branch->codigo,
                'branch_name' => $branch->nombre_sucursal,
                'total_quantity' => $branchTotal,
                'min_stock' => $minStock,
                'status' => $status,
                'locations' => $branchStocks->map(fn ($stock): array => [
                    'location_id' => $stock->id_ubicacion,
                    'code' => $stock->ubicacion?->codigo,
                    'shelf' => $stock->ubicacion?->estante,
                    'level' => $stock->ubicacion?->nivel,
                    'bin' => $stock->ubicacion?->casillero,
                    'quantity' => (int) $stock->cantidad,
                ])->values()->all(),
            ];
        })->values()->all();

        return new StockAvailabilityResource([
            'product' => [
                'id' => $product->id_producto,
                'sku' => $product->codigo,
                'barcode' => $product->codigo_barras,
                'name' => $product->nombre,
                'brand' => $product->marca ?? $product->fabricante?->nombre,
                'model' => $product->modelo,
                'unit' => $product->unidad?->nombre ?? $product->unidad?->abreviatura,
                'min_stock' => (int) $product->stock_minimo,
                'package_type' => $product->encapsulado,
                'voltage' => $product->voltaje_operacion,
                'tolerance' => $product->tolerancia,
                'category' => [
                    'id' => $product->categoria?->id_categoria,
                    'name' => $product->categoria?->nombre_categoria,
                ],
            ],
            'total_stock' => $totalStock,
            'branches' => $branchMatrix,
        ]);
    }

    /**
     * GET /api/stock/by-branch/{branch}
     *
     * Inventario detallado de una sucursal específica con filtros técnicos y de ubicación física.
     */
    public function byBranch(BranchStockRequest $request, Sucursal $branch): AnonymousResourceCollection
    {
        $branchId = $branch->id_sucursal;
        $onlyAvailable = $request->boolean('only_available');
        $locationId = $request->filled('location_id') ? $request->integer('location_id') : null;
        $shelf = $request->filled('shelf') ? $request->string('shelf')->toString() : null;
        $level = $request->filled('level') ? $request->string('level')->toString() : null;
        $bin = $request->filled('bin') ? $request->string('bin')->toString() : null;

        $applyStockScope = function (Builder|HasMany $stocks) use ($branchId, $onlyAvailable, $locationId, $shelf, $level, $bin): void {
            $stocks->where('id_sucursal', $branchId);

            if ($onlyAvailable) {
                $stocks->where('cantidad', '>', 0);
            }

            if ($locationId !== null) {
                $stocks->where('id_ubicacion', $locationId);
            }

            if ($shelf !== null || $level !== null || $bin !== null) {
                $stocks->whereHas('ubicacion', function (Builder $ubicacion) use ($shelf, $level, $bin): void {
                    if ($shelf !== null) {
                        $ubicacion->where('estante', $shelf);
                    }
                    if ($level !== null) {
                        $ubicacion->where('nivel', $level);
                    }
                    if ($bin !== null) {
                        $ubicacion->where('casillero', $bin);
                    }
                });
            }
        };

        $query = Producto::query()
            ->with([
                'categoria',
                'fabricante',
                'unidad',
                'stocks' => function ($stocks) use ($applyStockScope): void {
                    $applyStockScope($stocks);
                    $stocks->with(['sucursal', 'ubicacion']);
                },
            ])
            ->where('estado', 'activo')
            ->whereHas('stocks', $applyStockScope);

        $this->applyTechnicalFilters($query, $request);

        $perPage = $request->integer('per_page', 15);

        return StockSearchResource::collection(
            $query->orderBy('nombre')->paginate($perPage)->withQueryString()
        );
    }

    private function applyTechnicalFilters(Builder $query, SearchStockRequest|BranchStockRequest $request): void
    {
        if ($request->filled('q')) {
            $search = $request->string('q')->toString();
            $query->where(function (Builder $products) use ($search): void {
                $products
                    ->where('codigo', 'like', "%{$search}%")
                    ->orWhere('codigo_barras', 'like', "%{$search}%")
                    ->orWhere('nombre', 'like', "%{$search}%")
                    ->orWhere('marca', 'like', "%{$search}%")
                    ->orWhere('modelo', 'like', "%{$search}%")
                    ->orWhereRaw('CAST(especificaciones_extra AS CHAR) LIKE ?', ["%{$search}%"])
                    ->orWhereHas('atributos', function (Builder $attributes) use ($search): void {
                        $attributes->where('nombre_atributo', 'like', "%{$search}%")
                            ->orWhere('producto_atributo_valores.valor_texto', 'like', "%{$search}%")
                            ->orWhereRaw('CAST(producto_atributo_valores.valor_numero AS CHAR) LIKE ?', ["%{$search}%"]);
                    });
            });
        }

        if ($request->filled('category_id')) {
            $query->where('id_categoria', $request->integer('category_id'));
        }

        if ($request->filled('package_type')) {
            $query->where('encapsulado', 'like', '%'.$request->string('package_type')->toString().'%');
        }

        if ($request->filled('voltage')) {
            $query->where('voltaje_operacion', 'like', '%'.$request->string('voltage')->toString().'%');
        }
    }
}
