<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mensajes_internos', function (Blueprint $table): void {
            $table->id('id_mensaje');
            $table->foreignId('id_usuario_remitente')->constrained('usuarios', 'id_usuario');
            $table->string('rol_destino', 30)->default('todos');
            $table->foreignId('id_usuario_destino')->nullable()->constrained('usuarios', 'id_usuario');
            $table->foreignId('id_sucursal')->nullable()->constrained('sucursales', 'id_sucursal');
            $table->foreignId('id_producto')->nullable()->constrained('productos', 'id_producto');
            $table->string('categoria', 40)->default('aviso_general');
            $table->string('prioridad', 20)->default('normal');
            $table->string('asunto', 150);
            $table->text('contenido');
            $table->string('estado', 20)->default('abierto');
            $table->foreignId('id_mensaje_padre')->nullable()
                ->constrained('mensajes_internos', 'id_mensaje')
                ->onDelete('cascade');
            $table->timestamps();

            $table->index(['rol_destino', 'estado']);
            $table->index(['id_usuario_destino', 'estado']);
            $table->index('id_mensaje_padre');
            $table->index('id_sucursal');
            $table->index('id_producto');
            $table->index('created_at');
        });

        DB::statement("ALTER TABLE mensajes_internos ADD CONSTRAINT chk_msg_rol_destino CHECK (rol_destino IN ('todos', 'admin', 'almacen', 'ventas'))");
        DB::statement("ALTER TABLE mensajes_internos ADD CONSTRAINT chk_msg_categoria CHECK (categoria IN ('solicitud_stock', 'consulta_venta', 'coordinacion_traslado', 'aviso_general'))");
        DB::statement("ALTER TABLE mensajes_internos ADD CONSTRAINT chk_msg_prioridad CHECK (prioridad IN ('normal', 'alta', 'urgente'))");
        DB::statement("ALTER TABLE mensajes_internos ADD CONSTRAINT chk_msg_estado CHECK (estado IN ('abierto', 'en_proceso', 'resuelto'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('mensajes_internos');
    }
};
