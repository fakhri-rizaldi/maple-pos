<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_revenue_and_hourly_sales_need_reports_sales()
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        foreach (['Dapur' => false, 'Kasir' => false, 'Owner' => true] as $role => $sees) {
            $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)))
                ->get(route('dashboard'))
                ->assertInertia(fn ($page) => $page->has('kitchen')
                    ->{$sees ? 'has' : 'missing'}('stats.revenue')
                    ->{$sees ? 'has' : 'missing'}('sales_by_hour'));
        }
    }
}
