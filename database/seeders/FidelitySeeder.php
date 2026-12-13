<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/** Test-only fixture for the design-fidelity diffs: the demo world (menu, tables, ingredients, suppliers) plus the design's sample user. Not part of DatabaseSeeder. */
class FidelitySeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DemoSeeder::class);

        User::create(['name' => 'Tazrin Nahar', 'username' => 'tazrin.nahar', 'pin' => '123456'])->assignRole('Kasir');
    }

    /** Extra rows one screenshot needs, on top of run(). Later screens add their keys here. */
    public static function state(string $key): void
    {
        match ($key) {
            // The error design shows "2 attempts left": two earlier misses, the test submits the third.
            'login-desktop-error' => User::firstWhere('username', 'tazrin.nahar')->forceFill(['failed_pin_attempts' => 2])->save(),
            'login-desktop-default', 'login-tablet-default' => null,
        };
    }
}
