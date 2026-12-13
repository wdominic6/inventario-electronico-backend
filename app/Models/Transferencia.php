<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transferencia extends Model
{
    protected $table = 'transferencias';

    protected $primaryKey = 'id_transferencia';

    public $timestamps = false;

    protected $fillable = [
        'codigo_transferencia',
        'id_sucursal_origen',
        'id_sucursal_destino',
        'id_usuario_solicitante',
        'id_usuario_aprobador',
        'id_usuario_receptor',
        'estado',
        'estado_logistico',
        'fecha_solicitud',
        'fecha_despacho',
        'fecha_recepcion',
    ];

    protected function casts(): array
    {
        return [
            'fecha_solicitud' => 'datetime',
            'fecha_despacho' => 'datetime',
            'fecha_recepcion' => 'datetime',
        ];
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal_origen', 'id_sucursal');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal_destino', 'id_sucursal');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_solicitante', 'id_usuario');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_aprobador', 'id_usuario');
    }

    public function receptor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_receptor', 'id_usuario');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleTransferencia::class, 'id_transferencia', 'id_transferencia')
            ->orderBy('id_detalle');
    }
}
