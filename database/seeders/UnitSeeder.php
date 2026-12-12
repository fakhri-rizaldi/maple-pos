<?php

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Gram', 'g', 'weight', 1, true],
            ['Kilogram', 'kg', 'weight', 1000, false],
            ['Milliliter', 'ml', 'volume', 1, true],
            ['Liter', 'L', 'volume', 1000, false],
            ['Piece', 'pcs', 'count', 1, true],
        ] as [$name, $symbol, $type, $factor, $base]) {
            Unit::updateOrCreate(['symbol' => $symbol], compact('name', 'type', 'factor') + ['is_base' => $base]);
        }
    }
}
