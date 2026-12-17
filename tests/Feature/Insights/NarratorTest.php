<?php

use App\Models\InsightRun;
use App\Models\User;
use App\Services\Insights\Cards;
use App\Services\Insights\Narrator;
use App\Services\Insights\Params;
use App\Services\Insights\Run;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['services.gemini.key' => 'secret-key', 'services.gemini.model' => 'gemini-4-hydrogen']);
});

/** Cards as Cards::build() makes them, with the template texts. */
function narratorCards(string ...$templates): array
{
    $all = [
        'opportunity' => ['opportunity', ['menu_a' => 'Cheese Burger', 'menu_b' => 'Iced Orange', 'attach_pct' => 78, 'days' => 30], ['price_a' => 35000, 'price_b' => 25000, 'price_together' => 60000], ['orders_a' => 412]],
        'warning' => ['warning', ['ingredient' => 'Cheddar slice', 'unit' => 'pcs', 'when' => 'on Fri 18 Dec', 'runs_out_on' => '2026-12-18', 'days_left' => 1.5, 'order_by' => 'tomorrow', 'order_by_date' => '2026-12-17'], [], ['daily_usage' => 12.5, 'stock' => 18]],
        'risk_cost' => ['risk', ['menu' => 'Cheese Burger', 'margin_before_pct' => 61, 'margin_after_pct' => 45, 'margin_drop_pct' => 26, 'days' => 30, 'cause' => 'Ground beef', 'cause_pct' => 12], ['price_before' => 35000, 'price_after' => 35000, 'cost_before' => 13650, 'cost_after' => 19250], []],
        'busiest' => ['info', ['day' => 'Saturday', 'date' => '2026-12-19', 'above_pct' => 23], ['forecast' => 11800000], []],
        'above' => ['info', ['diff_pct' => 17], ['actual' => 26700000, 'forecast' => 22820000], []],
    ];

    return array_map(function ($t) use ($all) {
        [$type, $facts, $money, $numbers] = $all[$t];
        $payload = ['template' => $t, 'facts' => $facts, 'money' => $money, 'numbers' => $numbers, 'ids' => ['menu' => 987654]];

        return ['type' => $type, 'score' => 1234567, 'confidence' => 'high', 'payload' => $payload] + Cards::text($payload);
    }, $templates);
}

function geminiSays(mixed $cards, string $status = 'completed'): array
{
    return ['status' => $status, 'steps' => [['type' => 'thought', 'summary' => 'hm'], ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => is_string($cards) ? $cards : json_encode(['cards' => $cards])]]]]];
}

const BURGER = ['title' => '78% of Cheese Burger orders include Iced Orange', 'body' => 'Guests who order Cheese Burger often add Iced Orange. Try a bundle near {price_together}.'];

it('sends exactly the allow-listed facts, with the key in a header only', function () {
    Http::fake(['*' => Http::response(geminiSays([]))]);
    Narrator::write(narratorCards('opportunity', 'warning', 'risk_cost', 'busiest', 'above'), new Params);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $r) {
        $body = $r->data();
        $prompt = $body['system_instruction'];
        unset($body['system_instruction']);
        expect($r->method())->toBe('POST')->and($r->url())->toBe('https://generativelanguage.googleapis.com/v1beta/interactions')->and($r->header('x-goog-api-key'))->toBe(['secret-key'])
            ->and($body)->toBe([
                'model' => 'gemini-4-hydrogen',
                'input' => '{"cards":['
                    .'{"type":"opportunity","menu_a":"Cheese Burger","menu_b":"Iced Orange","attach_pct":78,"days":30,"confidence":"high","placeholders":["{price_a}","{price_b}","{price_together}","{orders_a}"]},'
                    .'{"type":"warning","ingredient":"Cheddar slice","when":"on Fri 18 Dec","days_left":1.5,"order_by":"tomorrow","confidence":"high","placeholders":["{daily_usage}","{stock}"]},'
                    .'{"type":"risk","menu":"Cheese Burger","margin_before_pct":61,"margin_after_pct":45,"margin_drop_pct":26,"days":30,"cause":"Ground beef","cause_pct":12,"confidence":"high","placeholders":["{price_before}","{price_after}","{cost_before}","{cost_after}"]},'
                    .'{"type":"info","day":"Saturday","above_pct":23,"confidence":"high","placeholders":["{forecast}"]},'
                    .'{"type":"info","diff_pct":17,"confidence":"high","placeholders":["{actual}","{forecast}"]}]}',
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => ['type' => 'object', 'required' => ['cards'], 'properties' => ['cards' => ['type' => 'array', 'minItems' => 5, 'maxItems' => 5,
                    'items' => ['type' => 'object', 'required' => ['title', 'body'], 'properties' => ['title' => ['type' => 'string'], 'body' => ['type' => 'string']]]]]]],
                'generation_config' => ['thinking_level' => 'low', 'max_output_tokens' => 4096],
                'store' => false,
            ]);
        // The prompt is a fixed text: nothing of the outlet in it.
        expect($prompt)->toBe((new ReflectionClassConstant(Narrator::class, 'PROMPT'))->getValue())->and($r->body())->not->toContain('secret-key', '35000', '35.000', '412', '987654', '1234567', '13650');

        return true;
    });
});

it('fills in the amounts and marks the card', function () {
    Http::fake(['*' => Http::response(geminiSays([BURGER, ['title' => 'Cheddar slice runs out on Fri 18 Dec', 'body' => "About {daily_usage} go out a day and {stock} are left.\nOrder more tomorrow."]]))]);

    [$a, $b] = Narrator::write(narratorCards('opportunity', 'warning'), new Params);
    expect($a)->title->toBe(BURGER['title'])->body->toBe('Guests who order Cheese Burger often add Iced Orange. Try a bundle near Rp 60.000.')->source->toBe('gemini')->score->toBe(1234567)
        ->and($b['body'])->toBe('About 12,5 pcs go out a day and 18 pcs are left. Order more tomorrow.');
});

it('keeps the template of a card whose text breaks a rule, and Gemini for the rest', function (array $bad) {
    $cards = narratorCards('opportunity', 'opportunity');
    Http::fake(['*' => Http::response(geminiSays([$bad + BURGER, BURGER]))]);

    [$a, $b] = Narrator::write($cards, new Params);
    expect($a)->toBe($cards[0] + ['source' => 'template'])->and($b['source'])->toBe('gemini');
})->with([
    'invented number' => [['body' => 'Cheese Burger and Iced Orange sell together. A bundle can lift sales by 15%.']],
    'invented decimal' => [['body' => 'Cheese Burger goes with Iced Orange in 78.5% of orders. Make a bundle.']],
    'spelled out' => [['body' => 'Cheese Burger goes with Iced Orange in eighty percent of orders. Make a bundle.']],
    'half' => [['body' => 'More than half of Cheese Burger guests add Iced Orange. Make a bundle.']],
    'other digits' => [['body' => 'Cheese Burger goes with Iced Orange in ٩٠% of orders. Make a bundle.']],
    'currency on a known number' => [['body' => 'Cheese Burger and Iced Orange are popular. Make a bundle at Rp 78.']],
    'currency before a placeholder' => [['body' => 'Cheese Burger and Iced Orange are popular. Make a bundle at Rp {price_together}.']],
    'unknown placeholder' => [['body' => 'Cheese Burger and Iced Orange are popular. Make a bundle at {bundle_price}.']],
    'html' => [['body' => 'Cheese Burger and <b>Iced Orange</b> are popular. Make a bundle.']],
    'markdown' => [['body' => 'Cheese Burger and **Iced Orange** are popular. Make a bundle.']],
    'link' => [['body' => 'Cheese Burger and Iced Orange are popular. See www.example.com for more.']],
    'three sentences' => [['body' => 'Cheese Burger sells. Iced Orange sells too. Make a bundle.']],
    'too long' => [['body' => 'Cheese Burger and Iced Orange '.str_repeat('really ', 60).'sell.']],
    'empty body' => [['body' => '']],
    'about something else' => [['title' => 'Pizza sells well today', 'body' => 'Many guests like the pizza very much. Put it on the banner.']],
    'not a string' => [['title' => ['x']]],
]);

it('accepts known numbers however they are written, and numbers inside menu names', function () {
    $cards = narratorCards('opportunity', 'above');
    $cards[0]['payload']['facts'] = ['menu_a' => 'Duo 2 Burger (500g)', 'menu_b' => 'Double Espresso', 'attach_pct' => 78, 'days' => 30];
    Http::fake(['*' => Http::response(geminiSays([
        ['title' => 'Duo 2 Burger (500g) goes with Double Espresso', 'body' => 'In the last thirty days, seventy-eight percent of guests took both. Offer Double Espresso with every Duo 2 Burger (500g).'],
        ['title' => 'Sales were 17% above forecast', 'body' => 'You sold {actual} where {forecast} was expected. Check your stock.'],
    ]))]);

    expect(array_column(Narrator::write($cards, new Params), 'source'))->toBe(['gemini', 'gemini']);
});

it('falls back to templates when there is no usable answer', function (Closure $fake, int $requests) {
    Http::fake($fake);
    Log::spy();
    $cards = narratorCards('opportunity', 'busiest');

    expect(Narrator::write($cards, new Params))->toBe(array_map(fn ($c) => $c + ['source' => 'template'], $cards));
    Http::assertSentCount($requests);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => ! str_contains($message.json_encode($context), 'secret-key'));
})->with([
    'broken JSON' => [fn () => Http::response(geminiSays('{"cards": [')), 1],
    'no JSON at all' => [fn () => Http::response('<html>'), 1],
    'wrong count' => [fn () => Http::response(geminiSays([BURGER])), 1],
    'cut off' => [fn () => Http::response(geminiSays([BURGER, BURGER], 'incomplete')), 1],
    'bad key' => [fn () => Http::response(['error' => ['message' => 'API key secret-key not valid']], 400), 1],
    'redirect' => [fn () => Http::response('', 302, ['Location' => 'https://example.com']), 1],
    'limit reached' => [fn () => Http::response([], 429), 3],
    'server error' => [fn () => Http::response([], 503), 3],
    'timeout' => [fn () => Http::failedConnection('cURL error 28 secret-key'), 3],
]);

it('tries again after a busy answer', function () {
    Http::fakeSequence()->push([], 503)->push(geminiSays([BURGER]));

    expect(Narrator::write(narratorCards('opportunity'), new Params)[0]['source'])->toBe('gemini');
    Sleep::assertSleptTimes(1);
});

it('keeps all tries and waits together under a minute', function (int $slow, int $tries) {
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo($start = now()->startOfSecond());
    $timeouts = [];
    Http::fake(function (Request $r, array $options) use ($slow, &$timeouts) {
        $timeouts[] = $options['timeout'];
        test()->travel(min($slow, $options['timeout']))->seconds();

        return Http::failedConnection();
    });
    Narrator::write(narratorCards('opportunity'), new Params(['gemini' => ['max_retries' => 5, 'timeout_seconds' => 120]]));

    expect($timeouts)->toHaveCount($tries)->and($timeouts[0])->toBe(60)->and($start->diffInSeconds(now()))->toBeLessThanOrEqual(60.0);
})->with([[0, 5], [25, 3], [120, 1]]);

it('asks nobody without a key, when switched off, or without cards', function () {
    Http::fake();
    expect(Narrator::write(narratorCards('busiest'), new Params(['gemini' => ['enabled' => false]]))[0]['source'])->toBe('template')->and(Narrator::write([], new Params))->toBe([]);
    config(['services.gemini.key' => null]);
    expect(Narrator::write(narratorCards('busiest'), new Params)[0]['source'])->toBe('template');

    Http::assertNothingSent();
});

it('leaves out cards that do not fit the limit', function () {
    Http::fake(['*' => Http::response(geminiSays([BURGER]))]);
    $cards = narratorCards(...array_fill(0, 8, 'opportunity'));
    Narrator::write($cards, new Params(['gemini' => ['max_input_tokens' => 500]]));

    Http::assertSent(fn (Request $r) => strlen($r['input']) <= 1500 && count(json_decode($r['input'], true)['cards']) < 8);
});

it('finishes the run and tells the page whose texts they are', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta'));
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->actingAs(tap(User::factory()->create())->givePermissionTo('reports.insights'));
    $tea = dish('Tea', [])->id;
    foreach (range(1, 28) as $d) {
        soldOrder(CarbonImmutable::parse('2026-12-14')->subDays($d)->toDateString().' 12:00', [$tea => $d % 7 === 2 ? 3 : 1]); // Saturdays
    }
    $page = fn (bool $gemini, int $missing) => $this->get('/reports/insights')->assertDontSee('secret-key')->assertInertia(fn ($p) => $p->where('run.gemini', $gemini)->where('run.gemini_missing', $missing)->has('run.cards', 1));

    Http::fakeSequence()->push([], 401)->push(geminiSays([['title' => 'Saturday is your big day', 'body' => 'Saturday should bring {forecast}. Plan extra hands.']]));
    expect(Run::execute('manual'))->status->toBe('success')->error->toBeNull()->text_source->toBe('template');
    $page(false, 1);

    expect(Run::execute('manual'))->status->toBe('success')->text_source->toBe('gemini')->and(InsightRun::lastGood()->cards[0]->body)->toBe('Saturday should bring Rp 105.000. Plan extra hands.');
    $page(true, 0);

    config(['services.gemini.key' => null]);
    Run::execute('manual');
    $page(false, 0);
});
