<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Transfer\CancelTransferRequest;
use App\Http\Requests\Transfer\DispatchTransferRequest;
use App\Http\Requests\Transfer\IndexTransferRequest;
use App\Http\Requests\Transfer\ReceiveTransferRequest;
use App\Http\Requests\Transfer\StoreTransferRequest;
use App\Http\Resources\TransferResource;
use App\Models\Transferencia;
use App\Services\StockTransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TransferController extends Controller
{
    public function __construct(
        protected StockTransactionService $stockTransactionService
    ) {}

    /**
     * GET /api/transfers
     */
    public function index(IndexTransferRequest $request): AnonymousResourceCollection
    {
        $query = Transferencia::query()
            ->with($this->defaultRelations())
            ->withCount('detalles');

        if ($request->filled('status')) {
            $query->where('estado', $request->string('status')->toString());
        }

        if ($request->filled('logistic_status')) {
            $query->where('estado_logistico', $request->string('logistic_status')->toString());
        }

        if ($request->filled('source_branch_id')) {
            $query->where('id_sucursal_origen', $request->integer('source_branch_id'));
        }

        if ($request->filled('target_branch_id')) {
            $query->where('id_sucursal_destino', $request->integer('target_branch_id'));
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where('codigo_transferencia', 'like', "%{$search}%");
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return TransferResource::collection(
            $query->orderByDesc('id_transferencia')
                ->paginate($perPage)
                ->withQueryString()
        );
    }

    /**
     * POST /api/transfers
     */
    public function store(StoreTransferRequest $request): JsonResponse
    {
        $transferId = $this->stockTransactionService->createTransferRequest(
            $request->validated(),
            (int) $request->user()->id_usuario
        );

        $transfer = $this->loadTransfer($transferId);

        return (new TransferResource($transfer))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * GET /api/transfers/{transfer}
     */
    public function show(int $transfer): TransferResource|JsonResponse
    {
        $record = $this->loadTransfer($transfer);

        if (! $record) {
            return response()->json([
                'message' => 'La transferencia solicitada no existe.',
            ], 404);
        }

        return new TransferResource($record);
    }

    /**
     * POST /api/transfers/{transfer}/dispatch
     */
    public function dispatch(DispatchTransferRequest $request, int $transfer): TransferResource
    {
        $transferId = $this->stockTransactionService->dispatchTransfer(
            $transfer,
            $request->validated(),
            (int) $request->user()->id_usuario
        );

        return new TransferResource($this->loadTransfer($transferId));
    }

    /**
     * POST /api/transfers/{transfer}/receive
     */
    public function receive(ReceiveTransferRequest $request, int $transfer): TransferResource
    {
        $transferId = $this->stockTransactionService->receiveTransfer(
            $transfer,
            $request->validated(),
            (int) $request->user()->id_usuario
        );

        return new TransferResource($this->loadTransfer($transferId));
    }

    /**
     * POST /api/transfers/{transfer}/cancel
     */
    public function cancel(CancelTransferRequest $request, int $transfer): TransferResource
    {
        $transferId = $this->stockTransactionService->cancelTransfer(
            $transfer,
            $request->validated('reason'),
            (int) $request->user()->id_usuario
        );

        return new TransferResource($this->loadTransfer($transferId));
    }

    /**
     * @return array<int, string>
     */
    private function defaultRelations(): array
    {
        return [
            'sucursalOrigen',
            'sucursalDestino',
            'solicitante.rol',
            'aprobador.rol',
            'receptor.rol',
            'detalles.producto',
            'detalles.ubicacionOrigen',
            'detalles.ubicacionDestino',
        ];
    }

    private function loadTransfer(int $transferId): ?Transferencia
    {
        return Transferencia::query()
            ->with($this->defaultRelations())
            ->withCount('detalles')
            ->find($transferId);
    }
}
