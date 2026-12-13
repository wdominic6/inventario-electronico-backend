<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Stock;
use App\Models\Ubicacion;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransferWorkflowFeatureTest extends TestCase
{
    use DatabaseTransactions;

    public function test_flujo_completo_pendiente_despacho_recepcion_actualiza_stock_y_kardex(): void
    {
        $almacen = Usuario::query()->where('email', 'almacen@inventario.test')->firstOrFail();
        Sanctum::actingAs($almacen);

        $sourceLoc = Ubicacion::query()->where('id_sucursal', 1)->where('estado', 'disponible')->firstOrFail();
        $targetLoc = Ubicacion::query()->where('id_sucursal', 2)->where('estado', 'disponible')->firstOrFail();
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();

        // Asegurar stock suficiente en origen mediante entrada
        $this->postJson('/api/movements/entry', [
            'branch_id' => 1,
            'supplier_name' => 'Proveedor H8 Test',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'location_id' => $sourceLoc->id_ubicacion,
                    'quantity' => 25,
                    'unit_cost' => 2.50,
                ],
            ],
        ])->assertCreated();

        $originBefore = $this->currentStock(1, $sourceLoc->id_ubicacion, $product->id_producto);
        $targetBefore = $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto);

        // 1. Crear solicitud Pendiente (NO altera stock aún)
        $storeRes = $this->postJson('/api/transfers', [
            'source_branch_id' => 1,
            'target_branch_id' => 2,
            'reference_code' => 'TRA-WF-TEST-01',
            'notes' => 'Transferencia programada por estados',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'source_location_id' => $sourceLoc->id_ubicacion,
                    'target_location_id' => $targetLoc->id_ubicacion,
                    'quantity' => 10,
                ],
            ],
        ]);

        $storeRes->assertCreated()
            ->assertJsonPath('data.status', 'Pendiente')
            ->assertJsonPath('data.logistic_status', 'Sin Despachar')
            ->assertJsonPath('data.workflow_label', 'Pendiente');

        $transferId = (int) $storeRes->json('data.id');
        $this->assertSame($originBefore, $this->currentStock(1, $sourceLoc->id_ubicacion, $product->id_producto));
        $this->assertSame($targetBefore, $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto));

        // 2. Despachar -> descuenta origen y pasa a En Transito
        $this->postJson("/api/transfers/{$transferId}/dispatch", [
            'notes' => 'Despachado en furgoneta interna',
        ])->assertOk()
            ->assertJsonPath('data.status', 'Aprobada')
            ->assertJsonPath('data.logistic_status', 'En Transito')
            ->assertJsonPath('data.workflow_label', 'En tránsito');

        $this->assertSame($originBefore - 10, $this->currentStock(1, $sourceLoc->id_ubicacion, $product->id_producto));
        $this->assertSame($targetBefore, $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto));

        // 3. Confirmar recepción completa -> incrementa destino y pasa a Recibida Completa
        $this->postJson("/api/transfers/{$transferId}/receive", [
            'notes' => 'Recibido conforme en destino',
        ])->assertOk()
            ->assertJsonPath('data.logistic_status', 'Recibida Completa')
            ->assertJsonPath('data.workflow_label', 'Recibida');

        $this->assertSame($targetBefore + 10, $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto));

        $kardexCount = DB::table('movimientos_kardex')
            ->where('id_transferencia', $transferId)
            ->count();
        $this->assertSame(2, $kardexCount);
    }

    public function test_recepcion_parcial_calcula_diferencia_y_acredita_lo_recibido(): void
    {
        $almacen = Usuario::query()->where('email', 'almacen@inventario.test')->firstOrFail();
        Sanctum::actingAs($almacen);

        $sourceLoc = Ubicacion::query()->where('id_sucursal', 1)->where('estado', 'disponible')->firstOrFail();
        $targetLoc = Ubicacion::query()->where('id_sucursal', 2)->where('estado', 'disponible')->firstOrFail();
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();

        $this->postJson('/api/movements/entry', [
            'branch_id' => 1,
            'supplier_name' => 'Proveedor Parcial',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'location_id' => $sourceLoc->id_ubicacion,
                    'quantity' => 20,
                ],
            ],
        ])->assertCreated();

        $targetBefore = $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto);

        $createRes = $this->postJson('/api/transfers', [
            'source_branch_id' => 1,
            'target_branch_id' => 2,
            'reference_code' => 'TRA-WF-PARCIAL-01',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'source_location_id' => $sourceLoc->id_ubicacion,
                    'target_location_id' => $targetLoc->id_ubicacion,
                    'quantity' => 8,
                ],
            ],
        ])->assertCreated();

        $transferId = (int) $createRes->json('data.id');
        $detailId = (int) $createRes->json('data.items.0.id');

        $this->postJson("/api/transfers/{$transferId}/dispatch")->assertOk();

        $this->postJson("/api/transfers/{$transferId}/receive", [
            'items' => [
                [
                    'detail_id' => $detailId,
                    'received_quantity' => 6,
                    'difference_reason' => '2 unidades dañadas durante el traslado',
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.logistic_status', 'Recibida Parcial')
            ->assertJsonPath('data.items.0.received_quantity', 6)
            ->assertJsonPath('data.items.0.difference_quantity', 2);

        $this->assertSame($targetBefore + 6, $this->currentStock(2, $targetLoc->id_ubicacion, $product->id_producto));
    }

    public function test_cancelacion_y_validacion_de_stock_insuficiente_y_rol_ventas(): void
    {
        $almacen = Usuario::query()->where('email', 'almacen@inventario.test')->firstOrFail();
        $ventas = Usuario::query()->where('email', 'ventas@inventario.test')->firstOrFail();

        $sourceLoc = Ubicacion::query()->where('id_sucursal', 1)->where('estado', 'disponible')->firstOrFail();
        $targetLoc = Ubicacion::query()->where('id_sucursal', 2)->where('estado', 'disponible')->firstOrFail();
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();

        // Rol ventas no tiene acceso a /api/transfers
        Sanctum::actingAs($ventas);
        $this->getJson('/api/transfers')->assertStatus(403);

        Sanctum::actingAs($almacen);

        // Solicitud por encima del stock actual -> falla en dispatch con 409
        $excessQty = $this->currentStock(1, $sourceLoc->id_ubicacion, $product->id_producto) + 500;
        $pendingRes = $this->postJson('/api/transfers', [
            'source_branch_id' => 1,
            'target_branch_id' => 2,
            'reference_code' => 'TRA-WF-CANCEL-01',
            'items' => [
                [
                    'product_id' => $product->id_producto,
                    'source_location_id' => $sourceLoc->id_ubicacion,
                    'target_location_id' => $targetLoc->id_ubicacion,
                    'quantity' => $excessQty,
                ],
            ],
        ])->assertCreated();

        $transferId = (int) $pendingRes->json('data.id');

        $this->postJson("/api/transfers/{$transferId}/dispatch")->assertStatus(409);

        // Sigue Pendiente y puede cancelarse
        $this->postJson("/api/transfers/{$transferId}/cancel", [
            'reason' => 'Solicitud cancelada por stock insuficiente',
        ])->assertOk()
            ->assertJsonPath('data.status', 'Cancelada');

        // Una transferencia cancelada no puede volver a despacharse
        $this->postJson("/api/transfers/{$transferId}/dispatch")->assertStatus(409);
    }

    private function currentStock(int $branchId, int $locationId, int $productId): int
    {
        return (int) (Stock::query()
            ->where('id_sucursal', $branchId)
            ->where('id_ubicacion', $locationId)
            ->where('id_producto', $productId)
            ->value('cantidad') ?? 0);
    }
}
