<?php

namespace App\Http\Resources;

use App\Models\MensajeInterno;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CommunicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id_mensaje,
            'parent_id' => $this->id_mensaje_padre !== null ? (int) $this->id_mensaje_padre : null,
            'subject' => $this->asunto,
            'content' => $this->contenido,
            'category' => $this->categoria,
            'priority' => $this->prioridad,
            'status' => $this->estado,
            'target_role' => $this->rol_destino,
            'sender' => $this->whenLoaded('remitente', fn (): ?array => $this->formatUser($this->remitente)),
            'recipient' => $this->whenLoaded('destinatario', fn (): ?array => $this->formatUser($this->destinatario)),
            'branch' => $this->whenLoaded('sucursal', function (): ?array {
                if (! $this->sucursal) {
                    return null;
                }

                return [
                    'id' => (int) $this->sucursal->id_sucursal,
                    'code' => $this->sucursal->codigo,
                    'name' => $this->sucursal->nombre_sucursal,
                ];
            }),
            'product' => $this->whenLoaded('producto', function (): ?array {
                if (! $this->producto) {
                    return null;
                }

                return [
                    'id' => (int) $this->producto->id_producto,
                    'sku' => $this->producto->codigo,
                    'name' => $this->producto->nombre,
                ];
            }),
            'replies_count' => $this->whenCounted('respuestas'),
            'replies' => self::collection($this->whenLoaded('respuestas')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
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
}
