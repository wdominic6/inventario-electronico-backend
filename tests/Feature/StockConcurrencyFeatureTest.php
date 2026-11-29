<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Fabricante;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Stock;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Models\Usuario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StockConcurrencyFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Rol::query()->count() === 0) {
            $this->seed(DatabaseSeeder::class);
        }
    }

    public function test_dos_salidas_en_paralelo_con_procesos_concurrentes_no_generan_sobregiro(): void
    {
        $location = Ubicacion::query()->firstOrFail();
        $userId = (int) Usuario::query()
            ->where('email', 'almacen@inventario.test')
            ->value('id_usuario');

        $product = Producto::factory()->create([
            'id_categoria' => Categoria::query()->value('id_categoria'),
            'id_fabricante' => Fabricante::query()->value('id_fabricante'),
            'id_unidad' => UnidadMedida::query()->value('id_unidad'),
            'codigo' => 'CONC-PAR-'.strtoupper(uniqid()),
            'codigo_barras' => '77599'.random_int(10000000, 99999999),
            'estado' => 'activo',
        ]);

        $stock = Stock::query()->create([
            'id_producto' => $product->id_producto,
            'id_sucursal' => $location->id_sucursal,
            'id_ubicacion' => $location->id_ubicacion,
            'cantidad' => 10,
        ]);

        $workerScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$input = json_decode((string) getenv('CONC_INPUT'), true);
$payload = [
    'branch_id' => (int) $input['branch_id'],
    'reason' => 'sale',
    'reference_code' => (string) $input['reference_code'],
    'items' => [[
        'product_id' => (int) $input['product_id'],
        'location_id' => (int) $input['location_id'],
        'quantity' => 6,
    ]],
];

try {
    $result = app(App\Services\StockTransactionService::class)->registerExit($payload, (int) $input['user_id']);
    echo json_encode(['status' => 'ok', 'new_stock' => $result['items'][0]['new_stock']]);
} catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
    echo json_encode(['status' => 'conflict', 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
PHP;

        $baseEnv = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) config('database.connections.mysql.host'),
            'DB_PORT' => (string) config('database.connections.mysql.port'),
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'DB_USERNAME' => (string) config('database.connections.mysql.username'),
            'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        ]);

        $ref1 = 'CONC-PAR-A-'.uniqid();
        $ref2 = 'CONC-PAR-B-'.uniqid();

        try {
            $processA = new Process([PHP_BINARY, '-r', $workerScript], base_path(), array_merge($baseEnv, [
                'CONC_INPUT' => json_encode([
                    'branch_id' => $location->id_sucursal,
                    'product_id' => $product->id_producto,
                    'location_id' => $location->id_ubicacion,
                    'user_id' => $userId,
                    'reference_code' => $ref1,
                ]),
            ]), null, 60);

            $processB = new Process([PHP_BINARY, '-r', $workerScript], base_path(), array_merge($baseEnv, [
                'CONC_INPUT' => json_encode([
                    'branch_id' => $location->id_sucursal,
                    'product_id' => $product->id_producto,
                    'location_id' => $location->id_ubicacion,
                    'user_id' => $userId,
                    'reference_code' => $ref2,
                ]),
            ]), null, 60);

            // Ambas conexiones MySQL se lanzan en paralelo compitiendo por SELECT ... FOR UPDATE.
            $processA->start();
            $processB->start();

            $processA->wait();
            $processB->wait();

            $resultA = json_decode(trim($processA->getOutput()), true);
            $resultB = json_decode(trim($processB->getOutput()), true);

            $this->assertIsArray($resultA, 'Proceso A salida inválida: '.$processA->getOutput().' '.$processA->getErrorOutput());
            $this->assertIsArray($resultB, 'Proceso B salida inválida: '.$processB->getOutput().' '.$processB->getErrorOutput());

            $statuses = [$resultA['status'] ?? null, $resultB['status'] ?? null];
            sort($statuses);

            $this->assertSame(['conflict', 'ok'], $statuses, 'Exactamente una salida debe aprobarse y la otra rechazarse con 409 Conflict.');
            $this->assertSame(
                4,
                (int) Stock::query()->whereKey($stock->id_stock)->value('cantidad'),
                'El stock final debe quedar en 4 unidades sin sobregiro.'
            );
        } finally {
            $salidaIds = DB::table('salidas_inventario')
                ->whereIn('codigo_salida', [$ref1, $ref2])
                ->pluck('id_salida');

            DB::table('movimientos_kardex')->where('id_producto', $product->id_producto)->delete();
            if ($salidaIds->isNotEmpty()) {
                DB::table('detalles_salida')->whereIn('id_salida', $salidaIds)->delete();
                DB::table('salidas_inventario')->whereIn('id_salida', $salidaIds)->delete();
            }
            DB::table('stocks')->where('id_producto', $product->id_producto)->delete();
            DB::table('productos')->where('id_producto', $product->id_producto)->delete();
        }
    }
}
