<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);

        User::factory()->create(['name' => 'Owner', 'username' => 'owner'])->assignRole('Owner');

        // Sample menu and ingredients: local development only, never in production.
        app()->isLocal() && $this->call(DemoSeeder::class);
    }
}
