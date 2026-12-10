<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Carga 3 hilos iniciales realistas de comunicación operativa interna entre roles
 * (Ventas, Almacén y Administrador) para la demostración del Incremento.
 */
class ComunicacionesSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('mensajes_internos')->exists()) {
            return;
        }

        $adminId = DB::table('usuarios')->where('email', 'admin@inventario.test')->value('id_usuario');
        $ventasId = DB::table('usuarios')->where('email', 'ventas@inventario.test')->value('id_usuario');
        $almacenId = DB::table('usuarios')->where('email', 'almacen@inventario.test')->value('id_usuario');

        if (! $adminId || ! $ventasId || ! $almacenId) {
            return;
        }

        $sucursalPunoId = DB::table('sucursales')->where('codigo', 'SUC-PUN')->value('id_sucursal')
            ?? DB::table('sucursales')->orderBy('id_sucursal')->value('id_sucursal');
        $sucursalJuliacaId = DB::table('sucursales')->where('codigo', 'SUC-JUL')->value('id_sucursal')
            ?? $sucursalPunoId;
        $productoReleId = DB::table('productos')->where('codigo', 'MOD-RELE-5V-1CH')->value('id_producto')
            ?? DB::table('productos')->orderBy('id_producto')->value('id_producto');

        $now = now();

        DB::transaction(function () use (
            $adminId,
            $ventasId,
            $almacenId,
            $sucursalPunoId,
            $sucursalJuliacaId,
            $productoReleId,
            $now
        ): void {
            // Hilo 1: solicitud_stock (alta, abierto) — Ventas -> Almacén
            DB::table('mensajes_internos')->insert([
                'id_usuario_remitente' => $ventasId,
                'rol_destino' => 'almacen',
                'id_usuario_destino' => $almacenId,
                'id_sucursal' => $sucursalPunoId,
                'id_producto' => $productoReleId,
                'categoria' => 'solicitud_stock',
                'prioridad' => 'alta',
                'asunto' => 'Confirmación física y reposición de MOD-RELE-5V-1CH',
                'contenido' => 'Tenemos un pedido corporativo pendiente para módulos relé 5 V de 1 canal. Por favor confirmar existencias físicas en estantería de Sede Central Puno y coordinar reposición para Arequipa.',
                'estado' => 'abierto',
                'id_mensaje_padre' => null,
                'created_at' => $now->copy()->subHours(6),
                'updated_at' => $now->copy()->subHours(6),
            ]);

            // Hilo 2: coordinacion_traslado (normal, en_proceso) — Almacén -> Admin + 1 respuesta
            $hilo2Id = DB::table('mensajes_internos')->insertGetId([
                'id_usuario_remitente' => $almacenId,
                'rol_destino' => 'admin',
                'id_usuario_destino' => $adminId,
                'id_sucursal' => $sucursalJuliacaId,
                'id_producto' => null,
                'categoria' => 'coordinacion_traslado',
                'prioridad' => 'normal',
                'asunto' => 'Coordinación de despacho de traslado Juliaca → Puno',
                'contenido' => 'Se preparó el lote de resistencias y placas ESP32 para transferencia desde Sucursal Juliaca hacia Sede Central Puno. Quedamos atentos a la aprobación para despachar.',
                'estado' => 'en_proceso',
                'id_mensaje_padre' => null,
                'created_at' => $now->copy()->subHours(4),
                'updated_at' => $now->copy()->subHours(3),
            ]);

            DB::table('mensajes_internos')->insert([
                'id_usuario_remitente' => $adminId,
                'rol_destino' => 'almacen',
                'id_usuario_destino' => $almacenId,
                'id_sucursal' => $sucursalJuliacaId,
                'id_producto' => null,
                'categoria' => 'coordinacion_traslado',
                'prioridad' => 'normal',
                'asunto' => 'RE: Coordinación de despacho de traslado Juliaca → Puno',
                'contenido' => 'Aprobado el traslado. Procedan con el despacho registrando el comprobante y confirmen la recepción en Puno para actualizar el Kardex.',
                'estado' => 'en_proceso',
                'id_mensaje_padre' => $hilo2Id,
                'created_at' => $now->copy()->subHours(3),
                'updated_at' => $now->copy()->subHours(3),
            ]);

            // Hilo 3: aviso_general (normal, resuelto) — Admin -> Todos + 1 respuesta de confirmación
            $hilo3Id = DB::table('mensajes_internos')->insertGetId([
                'id_usuario_remitente' => $adminId,
                'rol_destino' => 'todos',
                'id_usuario_destino' => null,
                'id_sucursal' => $sucursalPunoId,
                'id_producto' => null,
                'categoria' => 'aviso_general',
                'prioridad' => 'normal',
                'asunto' => 'Actualización semanal de inventario mínimo y revisión de estanterías',
                'contenido' => 'Se recuerda a todo el equipo verificar los umbrales de stock mínimo y validar las etiquetas de ubicación física (estante/nivel/casillero) antes del cierre semanal.',
                'estado' => 'resuelto',
                'id_mensaje_padre' => null,
                'created_at' => $now->copy()->subDay(),
                'updated_at' => $now->copy()->subHours(18),
            ]);

            DB::table('mensajes_internos')->insert([
                'id_usuario_remitente' => $almacenId,
                'rol_destino' => 'admin',
                'id_usuario_destino' => $adminId,
                'id_sucursal' => $sucursalPunoId,
                'id_producto' => null,
                'categoria' => 'aviso_general',
                'prioridad' => 'normal',
                'asunto' => 'RE: Actualización semanal de inventario mínimo y revisión de estanterías',
                'contenido' => 'Recibido y completado. Se verificaron los 5 estantes (A–E) en Sede Central Puno y las alertas de bajo stock están actualizadas.',
                'estado' => 'resuelto',
                'id_mensaje_padre' => $hilo3Id,
                'created_at' => $now->copy()->subHours(18),
                'updated_at' => $now->copy()->subHours(18),
            ]);
        });
    }
}
