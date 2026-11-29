<?php

namespace Database\Seeders;

use App\Models\Sucursal;
use App\Models\Ubicacion;
use Illuminate\Database\Seeder;

class SucursalesUbicacionesSeeder extends Seeder
{
    public function run(): void
    {
        $sucursales = [
            ['SUC-PUN', 'PUN', 'Sede Central Puno', 'Jr. Lima 450, Puno', '+51 951 000 001'],
            ['SUC-JUL', 'JUL', 'Sucursal Juliaca', 'Av. Independencia 1200, Juliaca', '+51 951 000 002'],
            ['SUC-AQP', 'AQP', 'Sucursal Arequipa', 'Av. Ejército 800, Arequipa', '+51 951 000 003'],
        ];

        // Misma distribución física en las tres sucursales: 5 estantes x 4 niveles x 4 casilleros.
        $estantes = [
            'A' => 'Componentes pasivos (resistencias y condensadores)',
            'B' => 'Semiconductores y circuitos integrados',
            'C' => 'Microcontroladores y placas de desarrollo',
            'D' => 'Sensores',
            'E' => 'Módulos, displays y material de prototipado',
        ];

        foreach ($sucursales as [$codigoSucursal, $prefijoUbicacion, $nombre, $direccion, $telefono]) {
            $sucursal = Sucursal::factory()->create([
                'codigo' => $codigoSucursal,
                'nombre_sucursal' => $nombre,
                'direccion' => $direccion,
                'telefono' => $telefono,
            ]);

            foreach ($estantes as $estante => $descripcion) {
                for ($nivel = 1; $nivel <= 4; $nivel++) {
                    for ($casillero = 1; $casillero <= 4; $casillero++) {
                        $casilleroFormateado = sprintf('%02d', $casillero);

                        Ubicacion::factory()->create([
                            'id_sucursal' => $sucursal->id_sucursal,
                            'codigo' => sprintf('%s-%s%d-%s', $prefijoUbicacion, $estante, $nivel, $casilleroFormateado),
                            'estante' => $estante,
                            'nivel' => (string) $nivel,
                            'casillero' => $casilleroFormateado,
                            'descripcion' => $descripcion,
                        ]);
                    }
                }
            }
        }
    }
}
