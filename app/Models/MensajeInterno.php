<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MensajeInterno extends Model
{
    protected $table = 'mensajes_internos';

    protected $primaryKey = 'id_mensaje';

    protected $fillable = [
        'id_usuario_remitente',
        'rol_destino',
        'id_usuario_destino',
        'id_sucursal',
        'id_producto',
        'categoria',
        'prioridad',
        'asunto',
        'contenido',
        'estado',
        'id_mensaje_padre',
    ];

    public function remitente(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_remitente', 'id_usuario');
    }

    public function destinatario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_destino', 'id_usuario');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal', 'id_sucursal');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'id_producto', 'id_producto');
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_mensaje_padre', 'id_mensaje');
    }

    public function respuestas(): HasMany
    {
        return $this->hasMany(self::class, 'id_mensaje_padre', 'id_mensaje')
            ->orderBy('created_at')
            ->orderBy('id_mensaje');
    }

    public static function roleSlug(?string $roleName): string
    {
        return match ($roleName) {
            Rol::ADMINISTRADOR => 'admin',
            Rol::ALMACEN => 'almacen',
            Rol::VENTAS => 'ventas',
            default => 'todos',
        };
    }

    public function isVisibleTo(Usuario $user): bool
    {
        $roleSlug = self::roleSlug($user->nombreRol());

        if ($roleSlug === 'admin') {
            return true;
        }

        return in_array($this->rol_destino, ['todos', $roleSlug], true)
            || (int) $this->id_usuario_destino === (int) $user->id_usuario
            || (int) $this->id_usuario_remitente === (int) $user->id_usuario;
    }

    /**
     * Filtra los hilos visibles para el usuario autenticado (admin ve todos).
     */
    public function scopeVisibleFor(Builder $query, Usuario $user): Builder
    {
        $roleSlug = self::roleSlug($user->nombreRol());

        if ($roleSlug === 'admin') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($roleSlug, $user): void {
            $sub->whereIn('rol_destino', ['todos', $roleSlug])
                ->orWhere('id_usuario_destino', $user->id_usuario)
                ->orWhere('id_usuario_remitente', $user->id_usuario);
        });
    }
}
