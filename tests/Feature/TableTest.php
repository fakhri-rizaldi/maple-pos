<?php

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

function openBill(Table $table): void
{
    Bill::forceCreate(['number' => "B-{$table->id}", 'type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Guest', 'business_date' => today(), 'opened_at' => now()]);
}

it('creates a table with a random 32-char token', function () {
    $this->post('/tables', ['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => true])->assertRedirect();
    $other = Table::create(['name' => 'T5', 'area' => 'Main hall', 'seats' => 2, 'is_active' => true]);
    $table = Table::where('name', 'T4')->firstOrFail();

    expect($table->qr_token)->toMatch('/^[A-Za-z0-9]{32}$/')->not->toBe($other->qr_token);
    expect($table->guestUrl())->toBe(rtrim(config('app.url'), '/')."/t/{$table->qr_token}");
    $this->get('/tables')->assertOk();
    $this->post('/tables', ['name' => 'T4', 'area' => 'Terrace', 'seats' => 0])->assertSessionHasErrors(['name', 'seats']);
});

it('regenerating the token makes the old QR return 404', function () {
    $table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => true]);
    $old = $table->qr_token;
    $this->get("/t/{$old}")->assertOk();

    $this->post("/tables/{$table->id}/regenerate")->assertRedirect();

    expect($table->fresh()->qr_token)->not->toBe($old)->toHaveLength(32);
    $this->get("/t/{$old}")->assertNotFound();
    $this->get("/t/{$table->fresh()->qr_token}")->assertOk();
    expect(AuditLog::where('action', 'table.qr_regenerated')->count())->toBe(1);
});

it('refuses to deactivate or delete a table with an open bill', function () {
    $table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => true]);
    openBill($table);

    $this->putJson("/tables/{$table->id}", ['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => false])
        ->assertStatus(422)->assertJsonValidationErrors(['table' => 'Table T4 has an open bill']);
    $this->deleteJson("/tables/{$table->id}")->assertStatus(422)->assertJsonValidationErrors(['table' => 'Table T4 has an open bill']);
    expect($table->fresh())->is_active->toBeTrue();

    // Paid history still blocks delete: deactivate instead.
    DB::table('bills')->update(['status' => 'paid']);
    $this->deleteJson("/tables/{$table->id}")->assertStatus(422)->assertJsonValidationErrors(['table' => 'Table T4 has bills. Deactivate it instead.']);
    $this->put("/tables/{$table->id}", ['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => false])->assertRedirect();
    expect($table->fresh()->is_active)->toBeFalse();

    $free = Table::create(['name' => 'T9', 'area' => 'Main hall', 'seats' => 2]);
    $this->delete("/tables/{$free->id}")->assertRedirect();
    expect(Table::where('name', 'T9')->exists())->toBeFalse();
});

it('reads a form-encoded is_active=false as false and refuses it with an open bill', function () {
    $table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => true]);
    openBill($table);

    // Form-encoded (not JSON): the string "false" must not count as truthy.
    $this->put("/tables/{$table->id}", ['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => 'false'], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors(['table' => 'Table T4 has an open bill']);
    expect($table->fresh()->is_active)->toBeTrue();
});

it('keeps is_active when an update omits it', function () {
    $table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => false]);
    $this->put("/tables/{$table->id}", ['name' => 'T4', 'area' => 'Terrace', 'seats' => 6])->assertRedirect();
    expect($table->fresh())->is_active->toBeFalse()->area->toBe('Terrace');
});

it('blocks tables pages without master.tables', function () {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')));
    $this->get('/tables')->assertForbidden();
    $this->get('/tables/print')->assertForbidden();
    $this->post('/tables', ['name' => 'T1', 'area' => 'A', 'seats' => 2])->assertForbidden();
});
