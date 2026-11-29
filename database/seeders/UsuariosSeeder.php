<?php

namespace Database\Seeders;

use App\Models\Sucursal;
use App\Models\Usuario;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UsuariosSeeder extends Seeder
{
    /** Un usuario por rol. Las credenciales están documentadas en el README. */
    public function run(): void
    {
        $sucursalPuno = Sucursal::query()->where('codigo', 'SUC-PUN')->value('id_sucursal')
            ?? Sucursal::query()->orderBy('id_sucursal')->value('id_sucursal');
        $sucursalJuliaca = Sucursal::query()->where('codigo', 'SUC-JUL')->value('id_sucursal')
            ?? $sucursalPuno;

        Usuario::factory()->administrador()->create([
            'id_sucursal' => $sucursalPuno,
            'nombre' => 'Carlos',
            'apellido' => 'Mendoza Ríos',
            'email' => 'admin@inventario.test',
            'password_hash' => Hash::make('Admin#2026'),
        ]);

        Usuario::factory()->ventas()->create([
            'id_sucursal' => $sucursalJuliaca,
            'nombre' => 'Lucía',
            'apellido' => 'Fernández Torres',
            'email' => 'ventas@inventario.test',
            'password_hash' => Hash::make('Ventas#2026'),
        ]);

        Usuario::factory()->almacen()->create([
            'id_sucursal' => $sucursalPuno,
            'nombre' => 'Jorge',
            'apellido' => 'Huanca Condori',
            'email' => 'almacen@inventario.test',
            'password_hash' => Hash::make('Almacen#2026'),
        ]);
    }
}
