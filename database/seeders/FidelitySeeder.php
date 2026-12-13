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
            // The login error is produced by the test submitting a wrong PIN; no extra rows needed.
            'login-desktop-default', 'login-desktop-error', 'login-tablet-default' => null,
            // The shell diff signs in as the design's sample user; the dashboard body is masked.
            'shell-dashboard' => null,
        };
    }
}
