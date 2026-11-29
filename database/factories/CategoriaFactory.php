<?php

namespace Database\Factories;

use App\Models\Categoria;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Categoria> */
class CategoriaFactory extends Factory
{
    protected $model = Categoria::class;

    public function definition(): array
    {
        $categorias = [
            'Resistencias' => 'RES',
            'Condensadores' => 'CAP',
            'Semiconductores' => 'SEM',
            'Circuitos integrados' => 'CIR',
            'Microcontroladores' => 'MCU',
            'Placas de desarrollo' => 'PLA',
            'Sensores' => 'SEN',
            'Módulos y displays' => 'MOD',
            'Prototipado' => 'PRO',
        ];

        $nombre = fake()->unique()->randomElement(array_keys($categorias));

        return [
            'nombre_categoria' => $nombre,
            'prefijo_codigo' => $categorias[$nombre],
            'descripcion' => null,
        ];
    }
}
