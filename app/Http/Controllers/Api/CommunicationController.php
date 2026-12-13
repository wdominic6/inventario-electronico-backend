<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Communication\IndexCommunicationRequest;
use App\Http\Requests\Communication\ReplyCommunicationRequest;
use App\Http\Requests\Communication\StoreCommunicationRequest;
use App\Http\Requests\Communication\UpdateCommunicationStatusRequest;
use App\Http\Resources\CommunicationResource;
use App\Models\MensajeInterno;
use App\Models\Usuario;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommunicationController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * GET /api/communications
     */
    public function index(IndexCommunicationRequest $request): AnonymousResourceCollection
    {
        /** @var Usuario $user */
        $user = $request->user();
        $query = MensajeInterno::query()
            ->whereNull('id_mensaje_padre')
            ->visibleFor($user)
            ->with(['remitente.rol', 'destinatario.rol', 'sucursal', 'producto'])
            ->withCount('respuestas');

        if ($request->filled('status')) {
            $query->where('estado', $request->string('status')->toString());
        }

        if ($request->filled('category')) {
            $query->where('categoria', $request->string('category')->toString());
        }

        if ($request->filled('priority')) {
            $query->where('prioridad', $request->string('priority')->toString());
        }

        if ($request->filled('target_role')) {
            $query->where('rol_destino', $request->string('target_role')->toString());
        }

        if ($request->filled('branch_id')) {
            $query->where('id_sucursal', $request->integer('branch_id'));
        }

        if ($request->filled('product_id')) {
            $query->where('id_producto', $request->integer('product_id'));
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($sub) use ($search): void {
                $sub->where('asunto', 'like', "%{$search}%")
                    ->orWhere('contenido', 'like', "%{$search}%");
            });
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        $records = $query
            ->orderByRaw("FIELD(estado, 'abierto', 'en_proceso', 'resuelto')")
            ->orderByDesc('updated_at')
            ->orderByDesc('id_mensaje')
            ->paginate($perPage)
            ->withQueryString();

        return CommunicationResource::collection($records);
    }

    /**
     * GET /api/communications/summary
     */
    public function summary(Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user = $request->user();

        $baseQuery = MensajeInterno::query()
            ->whereNull('id_mensaje_padre')
            ->visibleFor($user);

        $open = (clone $baseQuery)->where('estado', 'abierto')->count();
        $inProcess = (clone $baseQuery)->where('estado', 'en_proceso')->count();
        $resolved = (clone $baseQuery)->where('estado', 'resuelto')->count();
        $urgentPending = (clone $baseQuery)
            ->whereIn('estado', ['abierto', 'en_proceso'])
            ->where('prioridad', 'urgente')
            ->count();

        return response()->json([
            'data' => [
                'open' => $open,
                'in_process' => $inProcess,
                'resolved' => $resolved,
                'pending' => $open + $inProcess,
                'urgent_pending' => $urgentPending,
            ],
        ]);
    }

    /**
     * POST /api/communications
     */
    public function store(StoreCommunicationRequest $request): JsonResponse
    {
        /** @var Usuario $user */
        $user = $request->user();
        $data = $request->validated();

        $message = MensajeInterno::query()->create([
            'id_usuario_remitente' => $user->id_usuario,
            'rol_destino' => $data['target_role'],
            'id_usuario_destino' => $data['recipient_user_id'] ?? null,
            'id_sucursal' => $data['branch_id'] ?? null,
            'id_producto' => $data['product_id'] ?? null,
            'categoria' => $data['category'],
            'prioridad' => $data['priority'],
            'asunto' => trim($data['subject']),
            'contenido' => trim($data['content']),
            'estado' => 'abierto',
            'id_mensaje_padre' => null,
        ]);

        $this->auditService->log(
            action: 'comm.create',
            entityType: 'mensajes_internos',
            entityId: (int) $message->id_mensaje,
            description: 'Nuevo hilo de comunicación interna: '.$message->asunto,
            details: [
                'target_role' => $message->rol_destino,
                'category' => $message->categoria,
                'priority' => $message->prioridad,
                'branch_id' => $message->id_sucursal,
                'product_id' => $message->id_producto,
            ],
            userId: (int) $user->id_usuario,
            request: $request
        );

        $message->load(['remitente.rol', 'destinatario.rol', 'sucursal', 'producto']);
        $message->loadCount('respuestas');

        return (new CommunicationResource($message))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * GET /api/communications/{communication}
     */
    public function show(Request $request, int $communication): CommunicationResource|JsonResponse
    {
        /** @var Usuario $user */
        $user = $request->user();
        $thread = $this->findRootThread($communication);

        if (! $thread) {
            return response()->json(['message' => 'El hilo de comunicación solicitado no existe.'], 404);
        }

        if (! $thread->isVisibleTo($user)) {
            return response()->json(['message' => 'No tiene permisos para ver este hilo de comunicación.'], 403);
        }

        $thread->load([
            'remitente.rol',
            'destinatario.rol',
            'sucursal',
            'producto',
            'respuestas.remitente.rol',
            'respuestas.destinatario.rol',
        ])->loadCount('respuestas');

        return new CommunicationResource($thread);
    }

    /**
     * POST /api/communications/{communication}/replies
     */
    public function reply(ReplyCommunicationRequest $request, int $communication): JsonResponse
    {
        /** @var Usuario $user */
        $user = $request->user();
        $parent = $this->findRootThread($communication);

        if (! $parent) {
            return response()->json(['message' => 'El hilo de comunicación solicitado no existe.'], 404);
        }

        if (! $parent->isVisibleTo($user)) {
            return response()->json(['message' => 'No tiene permisos para responder en este hilo de comunicación.'], 403);
        }

        $parent->loadMissing('remitente.rol');

        $replyTargetRole = (int) $parent->id_usuario_remitente === (int) $user->id_usuario
            ? $parent->rol_destino
            : MensajeInterno::roleSlug($parent->remitente?->nombreRol());

        $replyTargetUser = (int) $parent->id_usuario_remitente !== (int) $user->id_usuario
            ? $parent->id_usuario_remitente
            : $parent->id_usuario_destino;

        $reply = DB::transaction(function () use ($parent, $user, $request, $replyTargetRole, $replyTargetUser): MensajeInterno {
            $reply = MensajeInterno::query()->create([
                'id_usuario_remitente' => $user->id_usuario,
                'rol_destino' => $replyTargetRole,
                'id_usuario_destino' => $replyTargetUser,
                'id_sucursal' => $parent->id_sucursal,
                'id_producto' => $parent->id_producto,
                'categoria' => $parent->categoria,
                'prioridad' => $parent->prioridad,
                'asunto' => Str::limit('RE: '.$parent->asunto, 150, ''),
                'contenido' => trim($request->validated('content')),
                'estado' => $parent->estado,
                'id_mensaje_padre' => $parent->id_mensaje,
            ]);

            $parent->touch();

            return $reply;
        });

        $this->auditService->log(
            action: 'comm.reply',
            entityType: 'mensajes_internos',
            entityId: (int) $reply->id_mensaje,
            description: 'Respuesta en hilo interno #'.$parent->id_mensaje,
            details: ['parent_id' => (int) $parent->id_mensaje],
            userId: (int) $user->id_usuario,
            request: $request
        );

        $reply->load(['remitente.rol', 'destinatario.rol']);

        return (new CommunicationResource($reply))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * PATCH /api/communications/{communication}/status
     */
    public function updateStatus(UpdateCommunicationStatusRequest $request, int $communication): CommunicationResource|JsonResponse
    {
        /** @var Usuario $user */
        $user = $request->user();
        $parent = $this->findRootThread($communication);

        if (! $parent) {
            return response()->json(['message' => 'El hilo de comunicación solicitado no existe.'], 404);
        }

        if (! $parent->isVisibleTo($user)) {
            return response()->json(['message' => 'No tiene permisos para actualizar el estado de este hilo.'], 403);
        }

        $previousStatus = $parent->estado;
        $newStatus = $request->validated('status');

        DB::transaction(function () use ($parent, $newStatus): void {
            $parent->update(['estado' => $newStatus]);
            MensajeInterno::query()
                ->where('id_mensaje_padre', $parent->id_mensaje)
                ->update(['estado' => $newStatus]);
        });

        $this->auditService->log(
            action: 'comm.status',
            entityType: 'mensajes_internos',
            entityId: (int) $parent->id_mensaje,
            description: sprintf('Cambio de estado en hilo interno #%d: %s -> %s', $parent->id_mensaje, $previousStatus, $newStatus),
            details: ['status' => $newStatus],
            userId: (int) $user->id_usuario,
            request: $request,
            oldValues: ['estado' => $previousStatus]
        );

        $parent->refresh();
        $parent->load([
            'remitente.rol',
            'destinatario.rol',
            'sucursal',
            'producto',
            'respuestas.remitente.rol',
            'respuestas.destinatario.rol',
        ])->loadCount('respuestas');

        return new CommunicationResource($parent);
    }

    private function findRootThread(int $communicationId): ?MensajeInterno
    {
        return MensajeInterno::query()
            ->whereNull('id_mensaje_padre')
            ->where('id_mensaje', $communicationId)
            ->first();
    }
}
