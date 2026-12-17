<?php

use App\Models\BillFeedback;
use App\Models\ItemRating;
use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

it('lets a guest rate a paid bill from a phone, once, and shows the average on the POS card from 3 ratings', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $user = actingAsDemo('tazrin');
    ShiftService::open($user, 0, (string) Str::uuid());
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    $bill = function () use ($user, $burger) {
        $o = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]]], $user, (string) Str::uuid());
        PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $user);

        return BillFeedback::forBill($o->bill->fresh());
    };
    // Two earlier guests rated 4 and 5.
    foreach ([4, 5] as $stars) {
        ItemRating::create(['bill_feedback_id' => $bill()->id, 'menu_item_id' => $burger->id, 'stars' => $stars]);
    }
    $fb = $bill();

    $page = visit("/f/{$fb->token}")->resize(390, 844)
        ->assertSee('Rate your food')->assertSee('Cheese Burger')->assertDontSee('Rina')
        ->assertDisabled('button:has-text("Send feedback")')
        ->click('label:has-text("3 stars")')
        ->fill('internal:label="Comment (optional)"i', 'Tasty but a bit salty')
        ->click('button:has-text("Send feedback")')
        ->assertSee('Thank you!')
        ->assertNoJavaScriptErrors();
    expect(ItemRating::latest('id')->first()->only('stars', 'comment'))->toBe(['stars' => 3, 'comment' => 'Tasty but a bit salty']);
    $page->navigate("/f/{$fb->token}")->assertSee('Thank you!');

    $pos = visit('/pos')->resize(1440, 900);
    $pos->assertSee('4.0 (3)');
});
