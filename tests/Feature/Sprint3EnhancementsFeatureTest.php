<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Rol;
use App\Models\Ubicacion;
use App\Models\Usuario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Sprint3EnhancementsFeatureTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (Rol::query()->count() === 0) {
            $this->seed(DatabaseSeeder::class);
        }
    }

    public function test_rotacion_calcula_modelo_abc_valorizado_global_sin_sesgo_de_paginacion(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $full = $this->getJson('/api/reports/rotation?criterion=value&per_page=100')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'product_id',
                        'sku',
                        'name',
                        'category',
                        'movement_count',
                        'quantity_moved',
                        'rank',
                        'unit_cost',
                        'total_value',
                        'share_percent',
                        'cumulative_percent',
                        'abc_class',
                        'control_policy',
                    ],
                ],
                'links',
                'meta' => [
                    'current_page',
                    'last_page',
                    'per_page',
                    'total',
                    'abc_summary' => [
                        'criterion',
                        'total_products',
                        'total_quantity',
                        'total_value',
                        'class_a_count',
                        'class_b_count',
                        'class_c_count',
                        'class_a_value_share',
                        'pareto_top',
                    ],
                ],
            ]);

        $fullItems = $full->json('data');
        $this->assertGreaterThanOrEqual(4, count($fullItems));
        $this->assertSame('value', $full->json('meta.abc_summary.criterion'));
        $this->assertSame(1, $fullItems[0]['rank']);

        // Orden descendente estricto por valor movilizado
        for ($i = 1; $i < count($fullItems); $i++) {
            $this->assertLessThanOrEqual($fullItems[$i - 1]['total_value'], $fullItems[$i]['total_value']);
        }

        // Consistencia global al paginar: página 2 conserva exactamente el rank, abc_class y cumulative_percent
        $page2 = $this->getJson('/api/reports/rotation?criterion=value&per_page=2&page=2')
            ->assertOk();

        $page2First = $page2->json('data.0');
        $this->assertSame($fullItems[2]['product_id'], $page2First['product_id']);
        $this->assertSame($fullItems[2]['rank'], $page2First['rank']);
        $this->assertSame($fullItems[2]['abc_class'], $page2First['abc_class']);
        $this->assertSame($fullItems[2]['cumulative_percent'], $page2First['cumulative_percent']);

        // Criterio alternativo por volumen físico
        $byQuantity = $this->getJson('/api/reports/rotation?criterion=quantity&per_page=100')
            ->assertOk();
        $this->assertSame('quantity', $byQuantity->json('meta.abc_summary.criterion'));
    }

    public function test_dashboard_summary_incluye_salud_de_stock_y_desglose_por_sede_y_categoria(): void
    {
        Sanctum::actingAs($this->user('admin@inventario.test'));

        $res = $this->getJson('/api/reports/dashboard-summary')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'active_skus',
                    'inventory_value',
                    'low_stock_alerts',
                    'movements_today',
                    'movements_this_week',
                    'operational_branches',
                    'critical_stockout_alerts',
                    'monitored_stock_pairs',
                    'stock_health_rate',
                    'value_by_branch' => [
                        '*' => ['branch_id', 'branch_code', 'branch_name', 'total_units', 'inventory_value'],
                    ],
                    'value_by_category' => [
                        '*' => ['category_id', 'category_name', 'sku_count', 'inventory_value'],
                    ],
                ],
            ]);

        $healthRate = (float) $res->json('data.stock_health_rate');
        $this->assertGreaterThanOrEqual(0.0, $healthRate);
        $this->assertLessThanOrEqual(100.0, $healthRate);
        $this->assertCount(3, $res->json('data.value_by_branch'));
        $this->assertNotEmpty($res->json('data.value_by_category'));
    }

    public function test_exportaciones_csv_entregan_bom_utf8_respetan_permisos_y_mitigan_inyeccion(): void
    {
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();
        $location = Ubicacion::query()->where('id_sucursal', 1)->where('estado', 'disponible')->firstOrFail();

        Sanctum::actingAs($this->user('almacen@inventario.test'));

        // Movimiento con texto potencialmente peligroso en CSV para verificar saneamiento
        $this->postJson('/api/movements/entry', [
            'branch_id' => 1,
            'supplier_name' => 'Proveedor Export Test',
            'notes' => '=SUM(A1:A2)',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'location_id' => $location->id_ubicacion,
                    'quantity' => 5,
                ],
            ],
        ])->assertCreated();

        $kardexExport = $this->get("/api/reports/export/kardex/{$product->id_producto}");
        $kardexExport->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $kardexExport->headers->get('content-type'));
        $kardexBody = $kardexExport->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $kardexBody);
        $this->assertStringContainsString("'=SUM(A1:A2)", $kardexBody);

        // Ventas puede exportar inventario y alertas, pero no Kardex ni Rotación
        Sanctum::actingAs($this->user('ventas@inventario.test'));

        $invExport = $this->get('/api/reports/export/inventory');
        $invExport->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $invExport->streamedContent());

        $alertsExport = $this->get('/api/reports/export/alerts');
        $alertsExport->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $alertsExport->streamedContent());

        $this->getJson("/api/reports/export/kardex/{$product->id_producto}")->assertForbidden();
        $this->getJson('/api/reports/export/rotation')->assertForbidden();

        // Admin puede exportar rotación ABC
        Sanctum::actingAs($this->user('admin@inventario.test'));
        $rotExport = $this->get('/api/reports/export/rotation?criterion=value');
        $rotExport->assertOk();
        $rotBody = $rotExport->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $rotBody);
        $this->assertStringContainsString('Clase ABC', $rotBody);
    }

    public function test_crud_proveedores_y_vinculacion_con_entradas_de_inventario(): void
    {
        $ventas = $this->user('ventas@inventario.test');
        $almacen = $this->user('almacen@inventario.test');

        // Ventas puede consultar pero no crear proveedores
        Sanctum::actingAs($ventas);
        $this->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'ruc', 'contact_name', 'phone', 'email', 'address', 'is_active'],
                ],
            ]);

        $this->postJson('/api/suppliers', ['name' => 'Proveedor No Permitido'])->assertForbidden();

        // Almacén crea, actualiza y vincula un proveedor en entradas
        Sanctum::actingAs($almacen);
        $ruc = '20999'.random_int(100000, 999999);

        $created = $this->postJson('/api/suppliers', [
            'name' => 'Semiconductores del Altiplano S.A.C.',
            'ruc' => $ruc,
            'contact_name' => 'Lucía Mendoza',
            'phone' => '951000222',
            'email' => 'compras@altiplano.test',
            'address' => 'Jr. Puno 412',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Semiconductores del Altiplano S.A.C.');

        $supplierId = (int) $created->json('data.id');

        // RUC duplicado devuelve 422
        $this->postJson('/api/suppliers', [
            'name' => 'Otro Proveedor',
            'ruc' => $ruc,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['ruc']);

        $this->putJson("/api/suppliers/{$supplierId}", [
            'name' => 'Semiconductores del Altiplano E.I.R.L.',
            'ruc' => $ruc,
            'phone' => '951000333',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Semiconductores del Altiplano E.I.R.L.');

        $location = Ubicacion::query()->where('id_sucursal', 1)->where('estado', 'disponible')->firstOrFail();
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();

        $this->postJson('/api/movements/entry', [
            'branch_id' => 1,
            'supplier_id' => $supplierId,
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'location_id' => $location->id_ubicacion,
                    'quantity' => 3,
                    'unit_cost' => 4.25,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.supplier_id', $supplierId)
            ->assertJsonPath('data.supplier_name', 'Semiconductores del Altiplano E.I.R.L.');

        // Al tener entradas históricas, eliminar hace baja lógica (estado inactivo)
        $this->deleteJson("/api/suppliers/{$supplierId}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Proveedor sin entradas sí se elimina por completo
        $isolated = Proveedor::query()->create([
            'razon_social' => 'Proveedor Temporal Sin Entradas',
            'estado' => 'activo',
        ]);
        $this->deleteJson("/api/suppliers/{$isolated->id_proveedor}")
            ->assertNoContent();
    }

    private function user(string $email): Usuario
    {
        return Usuario::query()->where('email', $email)->firstOrFail();
    }
}
