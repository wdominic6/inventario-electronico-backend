<?php

namespace App\Services;

use App\Models\Proveedor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StockTransactionService
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Registra una entrada de mercancía dentro de una transacción ACID con bloqueo pesimista (FOR UPDATE).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function registerEntry(array $data, int $userId): array
    {
        return DB::transaction(function () use ($data, $userId): array {
            $branchId = (int) $data['branch_id'];
            $referenceCode = $data['reference_code'] ?? 'ENT-'.Str::upper(Str::random(10));
            $notes = $data['notes'] ?? null;

            // Ordenar ítems por product_id y location_id para prevenir deadlocks en MySQL 8.4 InnoDB
            $sortedItems = collect($data['items'])
                ->sortBy([
                    ['product_id', 'asc'],
                    ['location_id', 'asc'],
                ])
                ->values()
                ->all();

            $supplier = ! empty($data['supplier_id'])
                ? Proveedor::query()->findOrFail((int) $data['supplier_id'])
                : Proveedor::query()->firstOrCreate(
                    ['razon_social' => trim((string) ($data['supplier_name'] ?? 'Proveedor General'))],
                    ['estado' => 'activo']
                );

            $entryId = $this->insertHeader('entradas_inventario', 'id_entrada', $referenceCode, [
                'codigo_entrada' => $referenceCode,
                'id_sucursal' => $branchId,
                'id_proveedor' => $supplier->id_proveedor,
                'id_usuario' => $userId,
                'fecha_entrada' => now(),
                'estado' => 'Completado',
                'observacion' => $notes,
            ]);

            $items = [];
            foreach ($sortedItems as $item) {
                $productId = (int) $item['product_id'];
                $locationId = (int) $item['location_id'];
                $quantity = (int) $item['quantity'];

                $stock = $this->lockOrCreateStock($branchId, $productId, $locationId);
                $previous = (int) $stock->cantidad;
                $new = $previous + $quantity;

                DB::table('stocks')
                    ->where('id_stock', $stock->id_stock)
                    ->update([
                        'cantidad' => $new,
                        'updated_at' => now(),
                    ]);

                DB::table('detalles_entrada')->insert([
                    'id_entrada' => $entryId,
                    'id_producto' => $productId,
                    'id_ubicacion' => $locationId,
                    'cantidad' => $quantity,
                    'costo_unitario' => $item['unit_cost'] ?? null,
                ]);

                $kardexId = $this->writeKardex(
                    userId: $userId,
                    branchId: $branchId,
                    productId: $productId,
                    locationId: $locationId,
                    type: 'Entrada Compra',
                    quantity: $quantity,
                    previous: $previous,
                    result: $new,
                    notes: $notes,
                    entryId: $entryId
                );

                $items[] = [
                    'kardex_id' => $kardexId,
                    'product_id' => $productId,
                    'location_id' => $locationId,
                    'quantity' => $quantity,
                    'unit_cost' => isset($item['unit_cost']) ? (float) $item['unit_cost'] : null,
                    'previous_stock' => $previous,
                    'new_stock' => $new,
                    'stock_anterior' => $previous,
                    'stock_resultante' => $new,
                ];
            }

            $this->auditService->log(
                action: 'inventory.entry',
                entityType: 'entradas_inventario',
                entityId: $entryId,
                description: 'Entrada de inventario '.$referenceCode,
                details: ['branch_id' => $branchId, 'reference_code' => $referenceCode, 'items' => count($items)],
                userId: $userId
            );

            return [
                'id' => $entryId,
                'type' => 'entry',
                'branch_id' => $branchId,
                'reference_code' => $referenceCode,
                'supplier_id' => $supplier->id_proveedor,
                'supplier_name' => $data['supplier_name'] ?? $supplier->razon_social,
                'notes' => $notes,
                'items' => $items,
            ];
        }, 3);
    }

    /**
     * Registra una salida de mercancía validando stock disponible con bloqueo pesimista (FOR UPDATE).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function registerExit(array $data, int $userId): array
    {
        return DB::transaction(function () use ($data, $userId): array {
            $branchId = (int) $data['branch_id'];
            $referenceCode = $data['reference_code'] ?? 'SAL-'.Str::upper(Str::random(10));
            $reason = (string) $data['reason'];
            $notes = $data['notes'] ?? null;
            $observacion = $notes !== null && trim($notes) !== ''
                ? sprintf('[%s] %s', $reason, trim($notes))
                : $reason;

            // Ordenar ítems por product_id y location_id para prevenir deadlocks en MySQL 8.4 InnoDB
            $sortedItems = collect($data['items'])
                ->sortBy([
                    ['product_id', 'asc'],
                    ['location_id', 'asc'],
                ])
                ->values()
                ->all();

            $exitId = $this->insertHeader('salidas_inventario', 'id_salida', $referenceCode, [
                'codigo_salida' => $referenceCode,
                'id_sucursal' => $branchId,
                'id_usuario' => $userId,
                'cliente_referencia' => $data['customer_reference'] ?? null,
                'fecha_salida' => now(),
                'estado' => 'Completado',
                'observacion' => $observacion,
            ]);

            $kardexType = $reason === 'sale' ? 'Salida Venta' : 'Ajuste Negativo';

            $items = [];
            foreach ($sortedItems as $item) {
                $productId = (int) $item['product_id'];
                $locationId = (int) $item['location_id'];
                $quantity = (int) $item['quantity'];

                $stock = $this->lockStock($branchId, $productId, $locationId);
                $previous = (int) ($stock?->cantidad ?? 0);

                if ($previous < $quantity) {
                    throw new ConflictHttpException(sprintf(
                        'Stock insuficiente para el componente %s en la ubicación seleccionada. Disponible: %d, solicitado: %d.',
                        $this->productLabel($productId),
                        $previous,
                        $quantity
                    ));
                }

                $new = $previous - $quantity;
                DB::table('stocks')
                    ->where('id_stock', $stock->id_stock)
                    ->update([
                        'cantidad' => $new,
                        'updated_at' => now(),
                    ]);

                DB::table('detalles_salida')->insert([
                    'id_salida' => $exitId,
                    'id_producto' => $productId,
                    'id_ubicacion' => $locationId,
                    'cantidad' => $quantity,
                ]);

                $kardexId = $this->writeKardex(
                    userId: $userId,
                    branchId: $branchId,
                    productId: $productId,
                    locationId: $locationId,
                    type: $kardexType,
                    quantity: $quantity,
                    previous: $previous,
                    result: $new,
                    notes: $observacion,
                    exitId: $exitId
                );

                $items[] = [
                    'kardex_id' => $kardexId,
                    'product_id' => $productId,
                    'location_id' => $locationId,
                    'quantity' => $quantity,
                    'previous_stock' => $previous,
                    'new_stock' => $new,
                    'stock_anterior' => $previous,
                    'stock_resultante' => $new,
                ];
            }

            $this->auditService->log(
                action: 'inventory.exit',
                entityType: 'salidas_inventario',
                entityId: $exitId,
                description: 'Salida de inventario '.$referenceCode.' ('.$reason.')',
                details: ['branch_id' => $branchId, 'reason' => $reason, 'reference_code' => $referenceCode, 'items' => count($items)],
                userId: $userId
            );

            return [
                'id' => $exitId,
                'type' => 'exit',
                'branch_id' => $branchId,
                'reference_code' => $referenceCode,
                'reason' => $reason,
                'notes' => $notes,
                'items' => $items,
            ];
        }, 3);
    }

    /**
     * Registra un traslado entre sucursales dentro de una única transacción ACID con bloqueo pesimista.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function registerTransfer(array $data, int $userId): array
    {
        return DB::transaction(function () use ($data, $userId): array {
            $sourceBranchId = (int) $data['source_branch_id'];
            $targetBranchId = (int) $data['target_branch_id'];
            $referenceCode = $data['reference_code'] ?? 'TRA-'.Str::upper(Str::random(10));
            $notes = $data['notes'] ?? null;

            // Ordenar ítems de forma determinista para prevenir deadlocks entre sucursales
            $sortedItems = collect($data['items'])
                ->sortBy([
                    ['product_id', 'asc'],
                    ['source_location_id', 'asc'],
                    ['target_location_id', 'asc'],
                ])
                ->values()
                ->all();

            $transferId = $this->insertHeader('transferencias', 'id_transferencia', $referenceCode, [
                'codigo_transferencia' => $referenceCode,
                'id_sucursal_origen' => $sourceBranchId,
                'id_sucursal_destino' => $targetBranchId,
                'id_usuario_solicitante' => $userId,
                'estado' => 'Aprobada',
                'estado_logistico' => 'Recibida Completa',
                'fecha_solicitud' => now(),
                'fecha_despacho' => now(),
                'fecha_recepcion' => now(),
            ]);

            $items = [];
            foreach ($sortedItems as $item) {
                $productId = (int) $item['product_id'];
                $sourceLocationId = (int) $item['source_location_id'];
                $targetLocationId = (int) $item['target_location_id'];
                $quantity = (int) $item['quantity'];

                // Bloquear origen y destino en orden determinista por id_sucursal para evitar deadlocks cruzados (A->B vs B->A)
                if ($sourceBranchId < $targetBranchId) {
                    $source = $this->lockStock($sourceBranchId, $productId, $sourceLocationId);
                    $target = $this->lockOrCreateStock($targetBranchId, $productId, $targetLocationId);
                } else {
                    $target = $this->lockOrCreateStock($targetBranchId, $productId, $targetLocationId);
                    $source = $this->lockStock($sourceBranchId, $productId, $sourceLocationId);
                }

                $previous = (int) ($source?->cantidad ?? 0);
                if ($previous < $quantity) {
                    throw new ConflictHttpException(sprintf(
                        'Stock insuficiente en la sucursal de origen para trasladar el componente %s. Disponible: %d, solicitado: %d.',
                        $this->productLabel($productId),
                        $previous,
                        $quantity
                    ));
                }

                $new = $previous - $quantity;
                DB::table('stocks')
                    ->where('id_stock', $source->id_stock)
                    ->update([
                        'cantidad' => $new,
                        'updated_at' => now(),
                    ]);

                $targetPrevious = (int) $target->cantidad;
                $targetNew = $targetPrevious + $quantity;
                DB::table('stocks')
                    ->where('id_stock', $target->id_stock)
                    ->update([
                        'cantidad' => $targetNew,
                        'updated_at' => now(),
                    ]);

                DB::table('detalles_transferencia')->insert([
                    'id_transferencia' => $transferId,
                    'id_producto' => $productId,
                    'id_ubicacion_origen' => $sourceLocationId,
                    'id_ubicacion_destino' => $targetLocationId,
                    'cantidad_solicitada' => $quantity,
                    'cantidad_enviada' => $quantity,
                    'cantidad_recibida' => $quantity,
                ]);

                $sourceKardexId = $this->writeKardex(
                    userId: $userId,
                    branchId: $sourceBranchId,
                    productId: $productId,
                    locationId: $sourceLocationId,
                    type: 'Traslado Saliente',
                    quantity: $quantity,
                    previous: $previous,
                    result: $new,
                    notes: $notes,
                    transferId: $transferId
                );

                $targetKardexId = $this->writeKardex(
                    userId: $userId,
                    branchId: $targetBranchId,
                    productId: $productId,
                    locationId: $targetLocationId,
                    type: 'Traslado Entrante',
                    quantity: $quantity,
                    previous: $targetPrevious,
                    result: $targetNew,
                    notes: $notes,
                    transferId: $transferId
                );

                $items[] = [
                    'kardex_id' => $sourceKardexId,
                    'source_kardex_id' => $sourceKardexId,
                    'target_kardex_id' => $targetKardexId,
                    'product_id' => $productId,
                    'source_location_id' => $sourceLocationId,
                    'target_location_id' => $targetLocationId,
                    'quantity' => $quantity,
                    'previous_stock' => $previous,
                    'new_stock' => $new,
                    'target_previous_stock' => $targetPrevious,
                    'target_new_stock' => $targetNew,
                    'stock_anterior' => $previous,
                    'stock_resultante' => $new,
                ];
            }

            $this->auditService->log(
                action: 'inventory.transfer',
                entityType: 'transferencias',
                entityId: $transferId,
                description: 'Transferencia de inventario '.$referenceCode,
                details: [
                    'source_branch_id' => $sourceBranchId,
                    'target_branch_id' => $targetBranchId,
                    'reference_code' => $referenceCode,
                    'items' => count($items),
                ],
                userId: $userId
            );

            return [
                'id' => $transferId,
                'type' => 'transfer',
                'source_branch_id' => $sourceBranchId,
                'target_branch_id' => $targetBranchId,
                'reference_code' => $referenceCode,
                'notes' => $notes,
                'items' => $items,
            ];
        }, 3);
    }

    /**
     * Crea una solicitud de transferencia en estado Pendiente / Sin Despachar sin alterar el stock.
     *
     * @param  array<string, mixed>  $data
     */
    public function createTransferRequest(array $data, int $userId): int
    {
        return DB::transaction(function () use ($data, $userId): int {
            $sourceBranchId = (int) $data['source_branch_id'];
            $targetBranchId = (int) $data['target_branch_id'];
            $referenceCode = $data['reference_code'] ?? 'TRA-'.Str::upper(Str::random(10));

            $sortedItems = collect($data['items'])
                ->sortBy([
                    ['product_id', 'asc'],
                    ['source_location_id', 'asc'],
                    ['target_location_id', 'asc'],
                ])
                ->values()
                ->all();

            $transferId = $this->insertHeader('transferencias', 'id_transferencia', $referenceCode, [
                'codigo_transferencia' => $referenceCode,
                'id_sucursal_origen' => $sourceBranchId,
                'id_sucursal_destino' => $targetBranchId,
                'id_usuario_solicitante' => $userId,
                'estado' => 'Pendiente',
                'estado_logistico' => 'Sin Despachar',
                'fecha_solicitud' => now(),
                'fecha_despacho' => null,
                'fecha_recepcion' => null,
            ]);

            foreach ($sortedItems as $item) {
                DB::table('detalles_transferencia')->insert([
                    'id_transferencia' => $transferId,
                    'id_producto' => (int) $item['product_id'],
                    'id_ubicacion_origen' => (int) $item['source_location_id'],
                    'id_ubicacion_destino' => (int) $item['target_location_id'],
                    'cantidad_solicitada' => (int) $item['quantity'],
                    'cantidad_enviada' => 0,
                    'cantidad_recibida' => 0,
                    'cantidad_diferencia' => 0,
                    'motivo_diferencia' => null,
                ]);
            }

            $this->auditService->log(
                action: 'transfer.request',
                entityType: 'transferencias',
                entityId: $transferId,
                description: 'Solicitud de transferencia '.$referenceCode,
                details: [
                    'source_branch_id' => $sourceBranchId,
                    'target_branch_id' => $targetBranchId,
                    'reference_code' => $referenceCode,
                    'items' => count($sortedItems),
                    'notes' => $data['notes'] ?? null,
                ],
                userId: $userId
            );

            return $transferId;
        }, 3);
    }

    /**
     * Despacha una transferencia Pendiente: descuenta stock en origen con FOR UPDATE,
     * escribe Kardex (Traslado Saliente) y cambia estado a Aprobada / En Transito.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatchTransfer(int $transferId, array $data, int $userId): int
    {
        return DB::transaction(function () use ($transferId, $data, $userId): int {
            $transfer = DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->lockForUpdate()
                ->first();

            if (! $transfer) {
                throw new NotFoundHttpException('La transferencia solicitada no existe.');
            }

            if ($transfer->estado !== 'Pendiente' || $transfer->estado_logistico !== 'Sin Despachar') {
                throw new ConflictHttpException(sprintf(
                    'Solo se pueden despachar transferencias en estado Pendiente / Sin Despachar (actual: %s / %s).',
                    $transfer->estado,
                    $transfer->estado_logistico
                ));
            }

            $overrides = collect($data['items'] ?? [])->keyBy(fn (array $row): int => (int) $row['detail_id']);
            $details = DB::table('detalles_transferencia')
                ->where('id_transferencia', $transferId)
                ->orderBy('id_producto')
                ->orderBy('id_ubicacion_origen')
                ->get();

            $sourceBranchId = (int) $transfer->id_sucursal_origen;
            $notes = $data['notes'] ?? ('Despacho de transferencia '.$transfer->codigo_transferencia);

            foreach ($details as $detail) {
                $detailId = (int) $detail->id_detalle;
                $productId = (int) $detail->id_producto;
                $sourceLocationId = (int) $detail->id_ubicacion_origen;
                $requested = (int) $detail->cantidad_solicitada;
                $sentQty = $overrides->has($detailId)
                    ? (int) $overrides->get($detailId)['sent_quantity']
                    : $requested;

                if ($sentQty < 1 || $sentQty > $requested) {
                    throw ValidationException::withMessages([
                        'items' => [sprintf(
                            'La cantidad enviada (%d) para %s debe estar entre 1 y la cantidad solicitada (%d).',
                            $sentQty,
                            $this->productLabel($productId),
                            $requested
                        )],
                    ]);
                }

                $sourceStock = $this->lockStock($sourceBranchId, $productId, $sourceLocationId);
                $previous = (int) ($sourceStock?->cantidad ?? 0);

                if ($previous < $sentQty) {
                    throw new ConflictHttpException(sprintf(
                        'Stock insuficiente en sucursal de origen para despachar %s. Disponible: %d, requerido: %d.',
                        $this->productLabel($productId),
                        $previous,
                        $sentQty
                    ));
                }

                $new = $previous - $sentQty;
                DB::table('stocks')
                    ->where('id_stock', $sourceStock->id_stock)
                    ->update([
                        'cantidad' => $new,
                        'updated_at' => now(),
                    ]);

                DB::table('detalles_transferencia')
                    ->where('id_detalle', $detailId)
                    ->update([
                        'cantidad_enviada' => $sentQty,
                    ]);

                $this->writeKardex(
                    userId: $userId,
                    branchId: $sourceBranchId,
                    productId: $productId,
                    locationId: $sourceLocationId,
                    type: 'Traslado Saliente',
                    quantity: $sentQty,
                    previous: $previous,
                    result: $new,
                    notes: $notes,
                    transferId: $transferId
                );
            }

            DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->update([
                    'estado' => 'Aprobada',
                    'estado_logistico' => 'En Transito',
                    'id_usuario_aprobador' => $userId,
                    'fecha_despacho' => now(),
                ]);

            $this->auditService->log(
                action: 'transfer.dispatch',
                entityType: 'transferencias',
                entityId: $transferId,
                description: 'Despacho de transferencia '.$transfer->codigo_transferencia,
                details: ['source_branch_id' => $sourceBranchId, 'notes' => $data['notes'] ?? null],
                userId: $userId
            );

            return $transferId;
        }, 3);
    }

    /**
     * Confirma la recepción (total o parcial) de una transferencia En Transito:
     * incrementa stock en destino con FOR UPDATE y escribe Kardex (Traslado Entrante).
     *
     * @param  array<string, mixed>  $data
     */
    public function receiveTransfer(int $transferId, array $data, int $userId): int
    {
        return DB::transaction(function () use ($transferId, $data, $userId): int {
            $transfer = DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->lockForUpdate()
                ->first();

            if (! $transfer) {
                throw new NotFoundHttpException('La transferencia solicitada no existe.');
            }

            if ($transfer->estado !== 'Aprobada' || $transfer->estado_logistico !== 'En Transito') {
                throw new ConflictHttpException(sprintf(
                    'Solo se pueden recibir transferencias en estado Aprobada / En Transito (actual: %s / %s).',
                    $transfer->estado,
                    $transfer->estado_logistico
                ));
            }

            $targetBranchId = (int) $transfer->id_sucursal_destino;
            $overrides = collect($data['items'] ?? [])->keyBy(fn (array $row): int => (int) $row['detail_id']);
            $details = DB::table('detalles_transferencia')
                ->where('id_transferencia', $transferId)
                ->orderBy('id_producto')
                ->orderBy('id_ubicacion_destino')
                ->get();

            $notes = $data['notes'] ?? ('Recepción de transferencia '.$transfer->codigo_transferencia);
            $hasDifference = false;

            foreach ($details as $detail) {
                $detailId = (int) $detail->id_detalle;
                $productId = (int) $detail->id_producto;
                $sentQty = (int) $detail->cantidad_enviada;
                $override = $overrides->get($detailId);

                $receivedQty = $override !== null
                    ? (int) $override['received_quantity']
                    : $sentQty;

                if ($receivedQty < 0 || $receivedQty > $sentQty) {
                    throw ValidationException::withMessages([
                        'items' => [sprintf(
                            'La cantidad recibida (%d) para %s no puede superar la cantidad enviada (%d).',
                            $receivedQty,
                            $this->productLabel($productId),
                            $sentQty
                        )],
                    ]);
                }

                $targetLocationId = (int) ($override['target_location_id'] ?? $detail->id_ubicacion_destino);
                if ($targetLocationId <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Debe indicar una ubicación física de destino válida para confirmar la recepción.'],
                    ]);
                }

                $validLocation = DB::table('ubicaciones')
                    ->where('id_ubicacion', $targetLocationId)
                    ->where('id_sucursal', $targetBranchId)
                    ->where('estado', 'disponible')
                    ->exists();

                if (! $validLocation) {
                    throw ValidationException::withMessages([
                        'items' => ['La ubicación de destino no pertenece a la sucursal receptora o no está disponible.'],
                    ]);
                }

                $difference = $sentQty - $receivedQty;
                if ($difference > 0) {
                    $hasDifference = true;
                }

                if ($receivedQty > 0) {
                    $targetStock = $this->lockOrCreateStock($targetBranchId, $productId, $targetLocationId);
                    $targetPrevious = (int) $targetStock->cantidad;
                    $targetNew = $targetPrevious + $receivedQty;

                    DB::table('stocks')
                        ->where('id_stock', $targetStock->id_stock)
                        ->update([
                            'cantidad' => $targetNew,
                            'updated_at' => now(),
                        ]);

                    $this->writeKardex(
                        userId: $userId,
                        branchId: $targetBranchId,
                        productId: $productId,
                        locationId: $targetLocationId,
                        type: 'Traslado Entrante',
                        quantity: $receivedQty,
                        previous: $targetPrevious,
                        result: $targetNew,
                        notes: $notes,
                        transferId: $transferId
                    );
                }

                DB::table('detalles_transferencia')
                    ->where('id_detalle', $detailId)
                    ->update([
                        'id_ubicacion_destino' => $targetLocationId,
                        'cantidad_recibida' => $receivedQty,
                        'cantidad_diferencia' => $difference,
                        'motivo_diferencia' => $override['difference_reason'] ?? null,
                    ]);
            }

            $receivedAt = now();
            if ($transfer->fecha_despacho !== null) {
                $dispatchedAt = Carbon::parse($transfer->fecha_despacho);
                if ($receivedAt->lt($dispatchedAt)) {
                    $receivedAt = $dispatchedAt;
                }
            }

            $logisticStatus = $hasDifference ? 'Recibida Parcial' : 'Recibida Completa';

            DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->update([
                    'estado_logistico' => $logisticStatus,
                    'id_usuario_receptor' => $userId,
                    'fecha_recepcion' => $receivedAt,
                ]);

            $this->auditService->log(
                action: 'transfer.receive',
                entityType: 'transferencias',
                entityId: $transferId,
                description: sprintf('Recepción (%s) de transferencia %s', $logisticStatus, $transfer->codigo_transferencia),
                details: ['target_branch_id' => $targetBranchId, 'logistic_status' => $logisticStatus, 'notes' => $data['notes'] ?? null],
                userId: $userId
            );

            return $transferId;
        }, 3);
    }

    /**
     * Cancela una transferencia en estado Pendiente / Sin Despachar.
     */
    public function cancelTransfer(int $transferId, ?string $reason, int $userId): int
    {
        return DB::transaction(function () use ($transferId, $reason, $userId): int {
            $transfer = DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->lockForUpdate()
                ->first();

            if (! $transfer) {
                throw new NotFoundHttpException('La transferencia solicitada no existe.');
            }

            if ($transfer->estado !== 'Pendiente' || $transfer->estado_logistico !== 'Sin Despachar') {
                throw new ConflictHttpException(sprintf(
                    'Solo se pueden cancelar transferencias pendientes sin despachar (actual: %s / %s).',
                    $transfer->estado,
                    $transfer->estado_logistico
                ));
            }

            DB::table('transferencias')
                ->where('id_transferencia', $transferId)
                ->update([
                    'estado' => 'Cancelada',
                ]);

            $this->auditService->log(
                action: 'transfer.cancel',
                entityType: 'transferencias',
                entityId: $transferId,
                description: 'Cancelación de transferencia '.$transfer->codigo_transferencia,
                details: ['reason' => $reason],
                userId: $userId
            );

            return $transferId;
        }, 3);
    }

    /**
     * Inserta la cabecera de un movimiento. Si dos peticiones concurrentes usan el mismo
     * código de referencia (carrera que la validación previa no puede detectar), el índice
     * UNIQUE de la BD lo rechaza y se responde 409 Conflict en lugar de un error 500.
     *
     * @param  array<string, mixed>  $values
     */
    private function insertHeader(string $table, string $primaryKey, string $referenceCode, array $values): int
    {
        try {
            return (int) DB::table($table)->insertGetId($values, $primaryKey);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException(sprintf(
                'El código de referencia "%s" ya fue registrado por otra operación.',
                $referenceCode
            ));
        }
    }

    private function lockStock(int $branchId, int $productId, int $locationId): ?object
    {
        return DB::table('stocks')
            ->where('id_sucursal', $branchId)
            ->where('id_producto', $productId)
            ->where('id_ubicacion', $locationId)
            ->lockForUpdate()
            ->first();
    }

    private function lockOrCreateStock(int $branchId, int $productId, int $locationId): object
    {
        // Insertar primero con insertOrIgnore evita gap-lock deadlocks cuando dos transacciones
        // concurrentes intentan crear la misma fila bajo REPEATABLE READ en MySQL 8.4 InnoDB.
        DB::table('stocks')->insertOrIgnore([
            'id_producto' => $productId,
            'id_sucursal' => $branchId,
            'id_ubicacion' => $locationId,
            'cantidad' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->lockStock($branchId, $productId, $locationId)
            ?? throw new \RuntimeException('No se pudo bloquear el registro de stock.');
    }

    private function productLabel(int $productId): string
    {
        $product = DB::table('productos')
            ->where('id_producto', $productId)
            ->first(['codigo', 'nombre']);

        if (! $product) {
            return '#'.$productId;
        }

        return sprintf('"%s" (SKU: %s)', $product->nombre, $product->codigo);
    }

    private function writeKardex(
        int $userId,
        int $branchId,
        int $productId,
        int $locationId,
        string $type,
        int $quantity,
        int $previous,
        int $result,
        ?string $notes = null,
        ?int $entryId = null,
        ?int $exitId = null,
        ?int $adjustmentId = null,
        ?int $transferId = null
    ): int {
        $movementType = DB::table('tipos_movimiento')->where('nombre_tipo', $type)->value('id_tipo_movimiento');
        if ($movementType === null) {
            throw new \RuntimeException('No existe el tipo de movimiento configurado: '.$type);
        }

        return (int) DB::table('movimientos_kardex')->insertGetId([
            'id_producto' => $productId,
            'id_sucursal' => $branchId,
            'id_ubicacion' => $locationId,
            'id_usuario' => $userId,
            'id_tipo_movimiento' => $movementType,
            'id_entrada' => $entryId,
            'id_salida' => $exitId,
            'id_ajuste' => $adjustmentId,
            'id_transferencia' => $transferId,
            'cantidad' => $quantity,
            'stock_anterior' => $previous,
            'stock_resultante' => $result,
            'observacion' => $notes,
            'fecha_hora' => now(),
        ], 'id_movimiento_kardex');
    }
}
