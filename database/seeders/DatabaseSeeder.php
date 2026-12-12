<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);

        // Local gets the demo users (hendra is the Owner); any other environment gets the Owner named in the env.
        app()->isLocal() ? $this->call(DemoSeeder::class) : $this->seedOwner();
    }

    private function seedOwner(): void
    {
        $username = config('maple.owner_username');
        $pin = config('maple.owner_pin');
        if (! $username || ! preg_match('/^\d{6}$/', (string) $pin)) {
            throw new RuntimeException('Set OWNER_USERNAME and OWNER_PIN (exactly 6 digits) before seeding outside local.');
        }

        User::where('username', $username)->exists()
            || User::create(['name' => 'Owner', 'username' => $username, 'pin' => $pin])->assignRole('Owner');
    }
}
