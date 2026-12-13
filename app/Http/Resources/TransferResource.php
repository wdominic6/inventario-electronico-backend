<?php

namespace App\Http\Resources;

use App\Models\MensajeInterno;
use App\Models\Sucursal;
use App\Models\Ubicacion;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $workflowLabel = match (true) {
            $this->estado === 'Cancelada' => 'Cancelada',
            $this->estado === 'Rechazada' => 'Rechazada',
            $this->estado === 'Pendiente' => 'Pendiente',
            $this->estado_logistico === 'En Transito' => 'En tránsito',
            $this->estado_logistico === 'Recibida Parcial' => 'Recibida parcial',
            $this->estado_logistico === 'Recibida Completa' => 'Recibida',
            default => $this->estado_logistico ?? $this->estado,
        };

        return [
            'id' => (int) $this->id_transferencia,
            'reference_code' => $this->codigo_transferencia,
            'status' => $this->estado,
            'logistic_status' => $this->estado_logistico,
            'workflow_label' => $workflowLabel,
            'source_branch' => $this->whenLoaded('sucursalOrigen', fn (): ?array => $this->formatBranch($this->sucursalOrigen)),
            'target_branch' => $this->whenLoaded('sucursalDestino', fn (): ?array => $this->formatBranch($this->sucursalDestino)),
            'requester' => $this->whenLoaded('solicitante', fn (): ?array => $this->formatUser($this->solicitante)),
            'approver' => $this->whenLoaded('aprobador', fn (): ?array => $this->formatUser($this->aprobador)),
            'receiver' => $this->whenLoaded('receptor', fn (): ?array => $this->formatUser($this->receptor)),
            'requested_at' => $this->fecha_solicitud?->toISOString(),
            'dispatched_at' => $this->fecha_despacho?->toISOString(),
            'received_at' => $this->fecha_recepcion?->toISOString(),
            'items_count' => $this->whenCounted('detalles'),
            'items' => $this->whenLoaded('detalles', function () {
                return $this->detalles->map(fn ($detail): array => [
                    'id' => (int) $detail->id_detalle,
                    'product_id' => (int) $detail->id_producto,
                    'sku' => $detail->producto?->codigo,
                    'product_name' => $detail->producto?->nombre,
                    'source_location_id' => (int) $detail->id_ubicacion_origen,
                    'source_location_label' => $this->formatLocation($detail->ubicacionOrigen),
                    'target_location_id' => $detail->id_ubicacion_destino !== null ? (int) $detail->id_ubicacion_destino : null,
                    'target_location_label' => $this->formatLocation($detail->ubicacionDestino),
                    'requested_quantity' => (int) $detail->cantidad_solicitada,
                    'sent_quantity' => (int) $detail->cantidad_enviada,
                    'received_quantity' => (int) $detail->cantidad_recibida,
                    'difference_quantity' => (int) $detail->cantidad_diferencia,
                    'difference_reason' => $detail->motivo_diferencia,
                ])->values();
            }),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatBranch(?Sucursal $branch): ?array
    {
        if (! $branch) {
            return null;
        }

        return [
            'id' => (int) $branch->id_sucursal,
            'code' => $branch->codigo,
            'name' => $branch->nombre_sucursal,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatUser(?Usuario $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => (int) $user->id_usuario,
            'name' => trim($user->nombre.' '.$user->apellido),
            'email' => $user->email,
            'role' => MensajeInterno::roleSlug($user->nombreRol()),
        ];
    }

    private function formatLocation(?Ubicacion $location): ?string
    {
        if (! $location) {
            return null;
        }

        $parts = array_filter([
            $location->estante ? 'Estante '.$location->estante : null,
            $location->nivel ? 'Nivel '.$location->nivel : null,
            $location->casillero ? 'Casillero '.$location->casillero : null,
        ]);

        if ($location->codigo && $parts !== []) {
            return sprintf('%s (%s)', $location->codigo, implode(' · ', $parts));
        }

        return $location->codigo ?: (implode(' · ', $parts) ?: '#'.$location->id_ubicacion);
    }
}
