<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Stock;
use App\Models\Sucursal;
use App\Models\Ubicacion;
use App\Models\Usuario;
use App\Services\StockTransactionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportsFeatureTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (Rol::query()->count() === 0) {
            $this->seed(DatabaseSeeder::class);
        }
    }

    public function test_ventas_puede_consultar_stock_por_criterio_y_sucursal(): void
    {
        $ventas = $this->user('ventas@inventario.test');
        Sanctum::actingAs($ventas);

        $response = $this->getJson('/api/stock/search?q=RES&branch_id=1');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'sku',
                        'name',
                        'category' => ['id', 'name'],
                        'total_stock',
                        'stocks_by_branch' => [
                            '*' => [
                                'branch_id',
                                'branch_name',
                                'total_quantity',
                                'locations' => [
                                    '*' => ['location_id', 'shelf', 'level', 'bin', 'quantity'],
                                ],
                            ],
                        ],
                    ],
                ],
                'links',
                'meta',
            ]);

        $this->assertNotEmpty($response->json('data'));
        $this->assertTrue(
            collect($response->json('data'))
                ->contains(fn (array $product): bool => collect($product['stocks_by_branch'])
                    ->contains('branch_id', 1))
        );
    }

    public function test_busqueda_de_stock_exige_dos_caracteres(): void
    {
        Sanctum::actingAs($this->user('ventas@inventario.test'));

        $this->getJson('/api/stock/search?q=R')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);
    }

    public function test_alertas_de_stock_minimo_filtran_por_sucursal_y_severidad(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $response = $this->getJson('/api/alerts/low-stock?branch_id=2&severity=warning');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'product_id',
                        'sku',
                        'name',
                        'branch_id',
                        'branch_name',
                        'current_stock',
                        'min_stock',
                        'severity',
                    ],
                ],
                'links',
                'meta',
            ]);

        foreach ($response->json('data') as $alert) {
            $this->assertSame(2, $alert['branch_id']);
            $this->assertSame('warning', $alert['severity']);
            $this->assertGreaterThan(0, $alert['current_stock']);
            $this->assertLessThanOrEqual($alert['min_stock'], $alert['current_stock']);
        }

        $this->getJson('/api/alerts/low-stock?severity=critical')
            ->assertOk()
            ->assertJsonPath('data.0.severity', 'critical');
    }

    public function test_admin_puede_consultar_resumen_y_rotacion(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $this->getJson('/api/reports/dashboard-summary')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'active_skus',
                    'inventory_value',
                    'low_stock_alerts',
                    'movements_today',
                    'movements_this_week',
                    'operational_branches',
                ],
            ])
            ->assertJsonPath('data.operational_branches', 3);

        $rotation = $this->getJson('/api/reports/rotation?date_from=2026-01-01&date_to=2026-12-31');

        $rotation->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'product_id',
                        'sku',
                        'name',
                        'category',
                        'movement_count',
                        'quantity_moved',
                    ],
                ],
                'links',
                'meta',
            ]);

        $this->assertNotEmpty($rotation->json('data'));
    }

    public function test_almacen_puede_consultar_kardex_de_un_producto(): void
    {
        Sanctum::actingAs($this->user('almacen@inventario.test'));

        $product = Producto::query()->firstOrFail();

        $this->getJson("/api/reports/kardex/{$product->id_producto}?branch_id=1")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'type',
                        'factor',
                        'quantity',
                        'previous_stock',
                        'resulting_stock',
                        'branch' => ['id', 'name'],
                        'location' => ['id', 'shelf', 'level', 'bin'],
                        'user' => ['id', 'name'],
                        'created_at',
                    ],
                ],
                'links',
                'meta',
            ])
            ->assertJsonPath('data.0.branch.id', 1);
    }

    public function test_ventas_no_puede_consultar_reportes_administrativos(): void
    {
        Sanctum::actingAs($this->user('ventas@inventario.test'));

        $this->getJson('/api/reports/dashboard-summary')
            ->assertForbidden();

        $this->getJson('/api/reports/rotation')
            ->assertForbidden();
    }

    public function test_seeders_pueblan_campos_de_contrato_y_dashboard_tiene_valorizacion_positiva(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $response = $this->getJson('/api/reports/dashboard-summary')->assertOk();

        $this->assertGreaterThan(0, (float) $response->json('data.inventory_value'));
        $this->assertSame(0, Producto::query()->whereNull('costo_unitario')->count());
        $this->assertSame(0, Producto::query()->whereNull('precio_unitario')->count());
        $this->assertSame(0, Ubicacion::query()->whereNull('codigo')->count());
        $this->assertSame(0, Sucursal::query()->whereNull('codigo')->count());
        $this->assertSame(0, Categoria::query()->whereNull('prefijo_codigo')->count());
        $this->assertSame(0, Usuario::query()->whereNull('id_sucursal')->count());
    }

    public function test_busqueda_de_stock_acepta_only_available_booleano_y_evita_falso_positivo_por_sucursal(): void
    {
        Sanctum::actingAs($this->user('ventas@inventario.test'));

        $this->getJson('/api/stock/search?only_available=true')
            ->assertOk();

        // MOD-RELE-5V-1CH tiene stock en Puno (1) y Juliaca (2), pero 0 en Arequipa (3).
        $arequipaId = Sucursal::query()->where('codigo', 'SUC-AQP')->value('id_sucursal');

        $response = $this->getJson("/api/stock/search?q=MOD-RELE-5V-1CH&branch_id={$arequipaId}&only_available=true")
            ->assertOk();

        $this->assertCount(0, $response->json('data'));
    }

    public function test_endpoints_availability_y_by_branch_cumplen_contrato(): void
    {
        Sanctum::actingAs($this->user('ventas@inventario.test'));

        $product = Producto::query()->where('codigo', 'MOD-RELE-5V-1CH')->firstOrFail();
        $branch = Sucursal::query()->where('codigo', 'SUC-PUN')->firstOrFail();

        $availability = $this->getJson("/api/stock/availability/{$product->id_producto}")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'sku',
                    'name',
                    'total_stock',
                    'branches' => [
                        '*' => [
                            'branch_id',
                            'branch_code',
                            'branch_name',
                            'total_quantity',
                            'min_stock',
                            'status',
                            'locations',
                        ],
                    ],
                ],
            ]);

        $this->assertCount(3, $availability->json('data.branches'));
        $arequipa = collect($availability->json('data.branches'))->firstWhere('branch_code', 'SUC-AQP');
        $this->assertSame('out_of_stock', $arequipa['status']);
        $this->assertSame(0, $arequipa['total_quantity']);

        $byBranch = $this->getJson("/api/stock/by-branch/{$branch->id_sucursal}?shelf=A&only_available=true")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'sku',
                        'name',
                        'total_stock',
                        'stocks_by_branch',
                    ],
                ],
                'links',
                'meta',
            ]);

        $this->assertNotEmpty($byBranch->json('data'));
        foreach ($byBranch->json('data') as $item) {
            $this->assertCount(1, $item['stocks_by_branch']);
            $this->assertSame($branch->id_sucursal, $item['stocks_by_branch'][0]['branch_id']);
        }
    }

    public function test_filtros_de_fecha_parciales_en_rotacion_y_kardex_funcionan_e_incluyen_dia_final(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $product = Producto::query()->firstOrFail();
        $today = now()->toDateString();

        $this->getJson('/api/reports/rotation?date_from=2026-01-01')
            ->assertOk();

        $this->getJson("/api/reports/kardex/{$product->id_producto}?date_from=2026-01-01")
            ->assertOk();

        $kardexToday = $this->getJson("/api/reports/kardex/{$product->id_producto}?date_to={$today}")
            ->assertOk();

        $this->assertNotEmpty($kardexToday->json('data'));
    }

    public function test_sucursal_inactiva_se_excluye_de_alertas_y_dashboard(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $arequipa = Sucursal::query()->where('codigo', 'SUC-AQP')->firstOrFail();

        $beforeValue = (float) $this->getJson('/api/reports/dashboard-summary')->json('data.inventory_value');
        $beforeAlerts = (int) $this->getJson('/api/reports/dashboard-summary')->json('data.low_stock_alerts');

        $arequipa->update(['estado' => 'inactiva']);

        $afterSummary = $this->getJson('/api/reports/dashboard-summary')->assertOk();
        $this->assertLessThan($beforeValue, (float) $afterSummary->json('data.inventory_value'));
        $this->assertLessThan($beforeAlerts, (int) $afterSummary->json('data.low_stock_alerts'));

        $alerts = $this->getJson("/api/alerts/low-stock?branch_id={$arequipa->id_sucursal}")->assertOk();
        $this->assertCount(0, $alerts->json('data'));
    }

    public function test_rotacion_global_no_duplica_traslados_y_excluye_productos_inactivos(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $puno = Sucursal::query()->where('codigo', 'SUC-PUN')->firstOrFail();
        $juliaca = Sucursal::query()->where('codigo', 'SUC-JUL')->firstOrFail();
        $product = Producto::query()->where('codigo', 'RES-CF-220R')->firstOrFail();
        $sourceLocation = Stock::query()
            ->where('id_producto', $product->id_producto)
            ->where('id_sucursal', $puno->id_sucursal)
            ->value('id_ubicacion');
        $targetLocation = Ubicacion::query()
            ->where('id_sucursal', $juliaca->id_sucursal)
            ->value('id_ubicacion');

        $before = collect($this->getJson('/api/reports/rotation?per_page=100')->json('data'))
            ->firstWhere('product_id', $product->id_producto);

        app(StockTransactionService::class)->registerTransfer([
            'source_branch_id' => $puno->id_sucursal,
            'target_branch_id' => $juliaca->id_sucursal,
            'reference_code' => 'TRF-ROT-'.uniqid(),
            'items' => [[
                'product_id' => $product->id_producto,
                'source_location_id' => $sourceLocation,
                'target_location_id' => $targetLocation,
                'quantity' => 15,
            ]],
        ], $this->user('admin@inventario.test')->id_usuario);

        $after = collect($this->getJson('/api/reports/rotation?per_page=100')->json('data'))
            ->firstWhere('product_id', $product->id_producto);

        $this->assertSame($before['movement_count'] + 1, $after['movement_count']);
        $this->assertSame($before['quantity_moved'] + 15, $after['quantity_moved']);

        $product->update(['estado' => 'descontinuado']);
        $afterInactive = collect($this->getJson('/api/reports/rotation?per_page=100')->json('data'))
            ->firstWhere('product_id', $product->id_producto);
        $this->assertNull($afterInactive);
    }

    public function test_ruta_plantilla_api_user_fue_retirada(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $this->getJson('/api/user')->assertNotFound();
    }

    public function test_alertas_de_bajo_stock_incluyen_deficit_y_priorizan_criticas(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $response = $this->getJson('/api/alerts/low-stock?per_page=50')->assertOk();
        $alerts = $response->json('data');

        $this->assertNotEmpty($alerts);
        $this->assertSame('critical', $alerts[0]['severity']);
        $this->assertSame(0, $alerts[0]['current_stock']);

        $seenWarning = false;
        $previousWarningDeficit = PHP_INT_MAX;

        foreach ($alerts as $alert) {
            $expectedDeficit = max(0, $alert['min_stock'] - $alert['current_stock']);
            $this->assertSame($expectedDeficit, $alert['deficit']);

            if ($alert['severity'] === 'warning') {
                $seenWarning = true;
                $this->assertLessThanOrEqual($previousWarningDeficit, $alert['deficit']);
                $previousWarningDeficit = $alert['deficit'];
            } else {
                $this->assertFalse($seenWarning, 'Las alertas críticas deben aparecer antes que las advertencias.');
            }
        }
    }

    private function user(string $email): Usuario
    {
        return Usuario::query()
            ->where('email', $email)
            ->firstOrFail();
    }
}
