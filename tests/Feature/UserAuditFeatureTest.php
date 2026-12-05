<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\Sucursal;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserAuditFeatureTest extends TestCase
{
    use DatabaseTransactions;

    public function test_listado_y_filtros_de_usuarios_por_admin(): void
    {
        $admin = Usuario::query()->where('email', 'admin@inventario.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/users?role=almacen&is_active=1&q=almacen')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'almacen')
            ->assertJsonPath('data.0.is_active', true);
    }

    public function test_creacion_y_actualizacion_de_usuarios_registra_bitacora_de_auditoria(): void
    {
        $admin = Usuario::query()->where('email', 'admin@inventario.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $branch = Sucursal::query()->firstOrFail();

        $createResponse = $this->postJson('/api/users', [
            'name' => 'William Auditor Test',
            'email' => 'william.auditor@inventario.test',
            'password' => 'Auditor#2026',
            'role' => 'almacen',
            'branch_id' => $branch->id_sucursal,
            'is_active' => true,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.email', 'william.auditor@inventario.test')
            ->assertJsonPath('data.role', 'almacen')
            ->assertJsonPath('data.is_active', true);

        $userId = (int) $createResponse->json('data.id');

        $this->putJson("/api/users/{$userId}", [
            'name' => 'William Supervisor Almacén',
            'role' => 'ventas',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.name', 'William Supervisor Almacén')
            ->assertJsonPath('data.role', 'ventas')
            ->assertJsonPath('data.is_active', false);

        // Consulta de bitácora de auditoría filtrada por acción y usuario
        $today = now()->toDateString();
        $auditResponse = $this->getJson("/api/audit-logs?user_id={$admin->id_usuario}&action=user.updated&date_from={$today}&date_to={$today}");

        $auditResponse->assertOk()
            ->assertJsonPath('data.0.action', 'user.updated')
            ->assertJsonPath('data.0.user_id', $admin->id_usuario);
    }

    public function test_roles_no_administradores_no_acceden_a_usuarios_ni_auditoria(): void
    {
        $almacen = Usuario::query()->where('email', 'almacen@inventario.test')->firstOrFail();
        Sanctum::actingAs($almacen);

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/audit-logs')->assertForbidden();
    }

    public function test_admin_no_puede_desactivarse_ni_retirar_su_propio_rol_de_administrador(): void
    {
        $admin = Usuario::query()->where('email', 'admin@inventario.test')->firstOrFail();
        Sanctum::actingAs($admin);

        // Intento de auto-desactivación -> 409 Conflict
        $this->putJson("/api/users/{$admin->id_usuario}", [
            'is_active' => false,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'No puede desactivar su propia cuenta de administrador.');

        // Intento de retirar su propio rol de administrador -> 409 Conflict
        $this->putJson("/api/users/{$admin->id_usuario}", [
            'role' => 'ventas',
        ])->assertStatus(409)
            ->assertJsonPath('message', 'No puede retirar el rol de administrador de su propia cuenta.');

        $admin->refresh()->load('rol');
        $this->assertSame('activo', $admin->estado);
        $this->assertSame(Rol::ADMINISTRADOR, $admin->nombreRol());

        // Actualización válida del propio perfil manteniendo estado activo y rol admin -> 200 OK
        $this->putJson("/api/users/{$admin->id_usuario}", [
            'name' => 'Administrador Principal Actualizado',
            'role' => 'admin',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Administrador Principal Actualizado')
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.is_active', true);
    }

    public function test_admin_puede_desactivar_otro_administrador_si_queda_otro_activo(): void
    {
        $admin = Usuario::query()->where('email', 'admin@inventario.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $branch = Sucursal::query()->firstOrFail();

        $secondAdminResponse = $this->postJson('/api/users', [
            'name' => 'Segundo Admin Respaldo',
            'email' => 'admin.respaldo@inventario.test',
            'password' => 'Respaldo#2026',
            'role' => 'admin',
            'branch_id' => $branch->id_sucursal,
            'is_active' => true,
        ])->assertCreated();

        $secondAdminId = (int) $secondAdminResponse->json('data.id');

        $this->putJson("/api/users/{$secondAdminId}", [
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false);
    }
}
