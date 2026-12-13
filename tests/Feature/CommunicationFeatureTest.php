<?php

namespace Tests\Feature;

use App\Models\MensajeInterno;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommunicationFeatureTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ventas_crea_hilo_y_almacen_puede_listar_responder_y_cerrar(): void
    {
        $ventas = Usuario::query()->where('email', 'ventas@inventario.test')->firstOrFail();
        $almacen = Usuario::query()->where('email', 'almacen@inventario.test')->firstOrFail();
        $branch = Sucursal::query()->where('estado', 'activa')->firstOrFail();
        $product = Producto::query()->where('estado', 'activo')->firstOrFail();

        Sanctum::actingAs($ventas);

        $createResponse = $this->postJson('/api/communications', [
            'target_role' => 'almacen',
            'branch_id' => $branch->id_sucursal,
            'product_id' => $product->id_producto,
            'category' => 'solicitud_stock',
            'priority' => 'urgente',
            'subject' => 'Reposición urgente en mostrador',
            'content' => 'Se requieren 20 unidades para despacho corporativo de hoy.',
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.status', 'abierto')
            ->assertJsonPath('data.priority', 'urgente')
            ->assertJsonPath('data.target_role', 'almacen')
            ->assertJsonPath('data.branch.id', $branch->id_sucursal)
            ->assertJsonPath('data.product.id', $product->id_producto);

        $threadId = (int) $createResponse->json('data.id');

        Sanctum::actingAs($almacen);

        $this->getJson('/api/communications?status=abierto&priority=urgente')
            ->assertOk()
            ->assertJsonFragment(['id' => $threadId, 'subject' => 'Reposición urgente en mostrador']);

        $this->getJson('/api/communications/summary')
            ->assertOk()
            ->assertJsonStructure(['data' => ['open', 'in_process', 'resolved', 'pending', 'urgent_pending']]);

        $this->postJson("/api/communications/{$threadId}/replies", [
            'content' => 'Confirmado, se está preparando el lote desde estantería.',
        ])->assertCreated()
            ->assertJsonPath('data.parent_id', $threadId);

        $this->patchJson("/api/communications/{$threadId}/status", [
            'status' => 'en_proceso',
        ])->assertOk()
            ->assertJsonPath('data.status', 'en_proceso');

        $this->patchJson("/api/communications/{$threadId}/status", [
            'status' => 'resuelto',
        ])->assertOk()
            ->assertJsonPath('data.status', 'resuelto');

        $this->getJson("/api/communications/{$threadId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'resuelto')
            ->assertJsonCount(1, 'data.replies');
    }

    public function test_control_de_visibilidad_oculta_hilos_privados_a_otros_roles(): void
    {
        $admin = Usuario::query()->where('email', 'admin@inventario.test')->firstOrFail();
        $ventas = Usuario::query()->where('email', 'ventas@inventario.test')->firstOrFail();

        $privateThread = MensajeInterno::query()->create([
            'id_usuario_remitente' => $admin->id_usuario,
            'rol_destino' => 'almacen',
            'id_usuario_destino' => null,
            'categoria' => 'coordinacion_traslado',
            'prioridad' => 'alta',
            'asunto' => 'Auditoría interna de estantes',
            'contenido' => 'Solo visible para admin y almacén.',
            'estado' => 'abierto',
        ]);

        Sanctum::actingAs($ventas);

        $this->getJson("/api/communications/{$privateThread->id_mensaje}")
            ->assertStatus(403);

        $this->postJson("/api/communications/{$privateThread->id_mensaje}/replies", [
            'content' => 'Intento no autorizado',
        ])->assertStatus(403);

        $this->patchJson("/api/communications/{$privateThread->id_mensaje}/status", [
            'status' => 'resuelto',
        ])->assertStatus(403);
    }

    public function test_validacion_en_espanol_al_crear_hilo_invalido(): void
    {
        $ventas = Usuario::query()->where('email', 'ventas@inventario.test')->firstOrFail();
        Sanctum::actingAs($ventas);

        $this->postJson('/api/communications', [
            'target_role' => 'almacen',
            'category' => 'categoria_inexistente',
            'priority' => 'normal',
            'subject' => '',
            'content' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['category', 'subject', 'content']);
    }
}
