<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetalleTransferencia extends Model
{
    protected $table = 'detalles_transferencia';

    protected $primaryKey = 'id_detalle';

    public $timestamps = false;

    protected $fillable = [
        'id_transferencia',
        'id_producto',
        'id_ubicacion_origen',
        'id_ubicacion_destino',
        'cantidad_solicitada',
        'cantidad_enviada',
        'cantidad_recibida',
        'cantidad_diferencia',
        'motivo_diferencia',
    ];

    protected function casts(): array
    {
        return [
            'cantidad_solicitada' => 'integer',
            'cantidad_enviada' => 'integer',
            'cantidad_recibida' => 'integer',
            'cantidad_diferencia' => 'integer',
        ];
    }

    public function transferencia(): BelongsTo
    {
        return $this->belongsTo(Transferencia::class, 'id_transferencia', 'id_transferencia');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'id_producto', 'id_producto');
    }

    public function ubicacionOrigen(): BelongsTo
    {
        return $this->belongsTo(Ubicacion::class, 'id_ubicacion_origen', 'id_ubicacion');
    }

    public function ubicacionDestino(): BelongsTo
    {
        return $this->belongsTo(Ubicacion::class, 'id_ubicacion_destino', 'id_ubicacion');
    }
}
