<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreSupplierRequest;
use App\Http\Requests\Catalog\UpdateSupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Models\Proveedor;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * GET /api/suppliers
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Proveedor::query();

        if ($request->filled('is_active')) {
            $query->where('estado', $request->boolean('is_active') ? 'activo' : 'inactivo');
        }

        if ($request->filled('q')) {
            $search = $request->string('q')->toString();
            $query->where(function ($subQuery) use ($search): void {
                $subQuery->where('razon_social', 'like', "%{$search}%")
                    ->orWhere('ruc', 'like', "%{$search}%")
                    ->orWhere('contacto', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return SupplierResource::collection(
            $query->orderBy('razon_social')->get()
        );
    }

    /**
     * GET /api/suppliers/{supplier}
     */
    public function show(Proveedor $supplier): SupplierResource
    {
        return new SupplierResource($supplier);
    }

    /**
     * POST /api/suppliers
     */
    public function store(StoreSupplierRequest $request): JsonResponse
    {
        $data = $request->validated();
        $payload = [
            'razon_social' => trim((string) $data['name']),
            'ruc' => ! empty($data['ruc']) ? $data['ruc'] : null,
            'contacto' => ! empty($data['contact_name']) ? $data['contact_name'] : null,
            'telefono' => ! empty($data['phone']) ? $data['phone'] : null,
            'email' => ! empty($data['email']) ? $data['email'] : null,
            'direccion' => ! empty($data['address']) ? $data['address'] : null,
            'estado' => ($data['is_active'] ?? true) ? 'activo' : 'inactivo',
        ];

        $supplier = Proveedor::query()->create($payload);

        $this->auditService->log(
            action: 'supplier.created',
            entityType: 'Supplier',
            entityId: $supplier->id_proveedor,
            description: 'Registro de proveedor '.$supplier->razon_social,
            details: $payload,
            request: $request
        );

        return (new SupplierResource($supplier))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * PUT /api/suppliers/{supplier}
     */
    public function update(UpdateSupplierRequest $request, Proveedor $supplier): SupplierResource
    {
        $data = $request->validated();
        $before = [
            'name' => $supplier->razon_social,
            'ruc' => $supplier->ruc,
            'estado' => $supplier->estado,
        ];

        $supplier->update([
            'razon_social' => trim((string) $data['name']),
            'ruc' => array_key_exists('ruc', $data) ? ($data['ruc'] ?: null) : $supplier->ruc,
            'contacto' => array_key_exists('contact_name', $data) ? ($data['contact_name'] ?: null) : $supplier->contacto,
            'telefono' => array_key_exists('phone', $data) ? ($data['phone'] ?: null) : $supplier->telefono,
            'email' => array_key_exists('email', $data) ? ($data['email'] ?: null) : $supplier->email,
            'direccion' => array_key_exists('address', $data) ? ($data['address'] ?: null) : $supplier->direccion,
            'estado' => array_key_exists('is_active', $data)
                ? ($data['is_active'] ? 'activo' : 'inactivo')
                : $supplier->estado,
        ]);

        $this->auditService->log(
            action: 'supplier.updated',
            entityType: 'Supplier',
            entityId: $supplier->id_proveedor,
            description: 'Actualización de proveedor '.$supplier->razon_social,
            details: ['before' => $before, 'after' => $request->validated()],
            request: $request
        );

        return new SupplierResource($supplier->fresh());
    }

    /**
     * DELETE /api/suppliers/{supplier}
     */
    public function destroy(Request $request, Proveedor $supplier): JsonResponse|Response
    {
        $hasEntries = DB::table('entradas_inventario')
            ->where('id_proveedor', $supplier->id_proveedor)
            ->exists();

        if ($hasEntries) {
            $supplier->update(['estado' => 'inactivo']);

            $this->auditService->log(
                action: 'supplier.deactivated',
                entityType: 'Supplier',
                entityId: $supplier->id_proveedor,
                description: 'Desactivación lógica de proveedor con entradas históricas: '.$supplier->razon_social,
                details: ['id' => $supplier->id_proveedor],
                request: $request
            );

            return response()->json([
                'message' => 'El proveedor tiene entradas registradas y fue marcado como inactivo para preservar el historial.',
                'data' => new SupplierResource($supplier->fresh()),
            ]);
        }

        $supplierId = $supplier->id_proveedor;
        $supplierName = $supplier->razon_social;
        $supplier->delete();

        $this->auditService->log(
            action: 'supplier.deleted',
            entityType: 'Supplier',
            entityId: $supplierId,
            description: 'Eliminación de proveedor '.$supplierName,
            details: ['id' => $supplierId],
            request: $request
        );

        return response()->noContent();
    }
}
