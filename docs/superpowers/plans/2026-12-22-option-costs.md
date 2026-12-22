# Option Costs and Line Cost Snapshot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Option choices (extras) count in HPP everywhere: the Edit item sheet shows what each choice costs, every order line keeps the ingredient cost of what was actually made at the moment it was sold, and reports and the bundle form use it.

**Architecture:** One function, `LineCost::of(MenuItem, choiceIds)`, prices `ingredientNeeds()` (the same needs the stock deduction uses) at each ingredient's `recipeCostPerBase()`. An `OrderLine` `creating` hook stores it in a new `order_lines.unit_cost` column, so plain lines, bundle component lines and seeded lines all get it, and a split copy keeps it via `replicate()`. `CostBreakdown::forPeriod` sums `qty × unit_cost` (falling back to `LineCost::of` at today's cost for a line without one) plus shared ingredients per portion as today. The front end shows choice costs from data it already has.

**Tech Stack:** Laravel 12, PHP 8.4, PostgreSQL, Inertia React/TS, Pest 4 (+ browser).

**Spec:** this conversation (22 Dec 2026). The user approved: (1) cost and margin per option in Edit item; (2) a snapshot of HPP per order line at sale time, including chosen options, with shared ingredients still added per portion and existing lines backfilled; and "bundles must behave the same".

## Global Constraints

- Reports' HPP = Σ paid, live lines `qty × unit_cost` + shared ingredients per portion (as `CostBreakdown::hpp` adds them today). Net sales, the payment window and the refund/void filters stay exactly as in `forPeriod` now.
- `unit_cost` is whole rupiah per unit (`int`, `round()`), nullable. `null` means "not known" and is priced at today's cost on read; it is never treated as 0.
- The stored cost uses `MenuItem::ingredientNeeds($choiceIds)` unchanged (each ingredient clamped at ≥ 0) and `Ingredient::recipeCostPerBase()`.
- The menu page's per-item HPP (`CostBreakdown::forItem`, "Cost per portion") stays the standard portion without options.
- Costs are shown only where cost already shows (Owner / `costs.manage`, and the bundle catalog's `$seesCost` rule).
- UI copy in English; every UI change checked at 375 / 744–800 / 1024 / 1440, touch targets ≥ 40px below 1280; fidelity tests stay ≤ 1% with no new masks.
- Tests run serially: `php -d memory_limit=2G vendor/bin/pest <paths>`; `npx vite build` before browser tests.

## Review Focus

- A line sold, then the ingredient's avg cost changes: yesterday's HPP must not move (Task 2 test `keeps the HPP of a past sale when the ingredient's cost changes later`).
- A choice that removes an ingredient ("No onion", negative adjustment): the line cost drops but never below the clamp; the option shows a negative extra cost, not an error (Task 1 and Task 4 tests).
- A split-bill copy of a line (`splitLine`) and a takeaway split: the copy keeps the per-unit `unit_cost` (Task 1 test).
- Lines written without the hook (`soldOrder()`'s `DB::table` insert): reports still price them at today's recipe cost, not 0 (Task 2 test).
- Bundle with a fixed item that has a required option (Iced Orange · temperature): HPP and margin in the bundle form cover the cheapest and dearest required choice (Task 5 test).

---

### Task 1: `unit_cost` snapshot on order lines

**Files:**
- Create: `app/Services/LineCost.php`
- Create: `database/migrations/2026_12_22_000003_add_unit_cost_to_order_lines.php`
- Modify: `app/Models/OrderLine.php` (cast + `creating` hook)
- Test: `tests/Feature/LineCostTest.php`

**Interfaces:**
- Produces: `LineCost::of(MenuItem $item, array $choiceIds): int` — `round(Σ ingredientNeeds($choiceIds)[id] × Ingredient(id)->recipeCostPerBase())`, one ingredient query per call.
- Produces: column `order_lines.unit_cost` (`integer`, nullable); `OrderLine` casts it to `integer`; `static::creating` sets `unit_cost ??= LineCost::of($line->menuItem, $line->choice_ids ?? [])` when `menu_item_id` is set.

- [ ] **Step 1: Write the failing tests** in `tests/Feature/LineCostTest.php` (setup like `TakeawayLineTest`: Unit/MenuCategory/Permission seeders, a Kasir, open shift; Bun avg_cost 2.000, Cheese avg_cost 3.000, Cheese Burger recipe 1 Bun; option group "Extras" with choice "Extra cheese" (+5.000, recipe +1 Cheese) and choice "No bun" (recipe −1 Bun)):
  - `it('stores the cost of the recipe and the chosen options on each line')`: place qty 2 with Extra cheese → `unit_cost` 5000; without options → 2000; with No bun → 0.
  - `it('stores it on bundle component lines too')`: a bundle (fixed Cheese Burger + group option Cheese Burger) placed once → every line's `unit_cost` is 2000.
  - `it('keeps the per-unit cost on a split copy')`: qty 3 line, `OrderService::splitLine($line, 1)` → both rows `unit_cost` 2000.
  - `it('keeps the stored cost when the ingredient cost changes later')`: place, then Bun avg_cost 9.000 → line still 2000.
- [ ] **Step 2: Run** `php -d memory_limit=2G vendor/bin/pest tests/Feature/LineCostTest.php` — expected FAIL (column/class missing).
- [ ] **Step 3: Implement** the migration, `LineCost::of`, the cast and the `creating` hook. No change to `OrderService::pricedLine` (the hook covers it, bundle lines and seeders).
- [ ] **Step 4: Run** the test file — expected PASS; also `tests/Feature/BundleTest.php tests/Feature/TakeawayLineTest.php tests/Feature/GuestOrderTest.php` stay green.
- [ ] **Step 5: Commit** `feat(costs): snapshot each order line's ingredient cost with its options`.

### Task 2: Reports use the snapshot

**Files:**
- Modify: `app/Services/CostBreakdown.php` (`forPeriod`)
- Test: `tests/Feature/LineCostTest.php` (append)

**Interfaces:**
- Consumes: `order_lines.unit_cost`, `LineCost::of` (Task 1).
- Produces: `CostBreakdown::forPeriod()` returns the same keys; `hpp` = Σ `qty × (unit_cost ?? LineCost::of(item, choice_ids))` + Σ shared per portion × qty.

- [ ] **Step 1: Write the failing tests** (pay through `PaymentService::pay` so the payment window holds):
  - `it('counts chosen extras in the HPP of the day')`: one Cheese Burger with Extra cheese paid today → `forPeriod(today, today)['hpp']` = 5000.
  - `it('keeps the HPP of a past sale when the ingredient\'s cost changes later')`: pay, change Bun avg_cost → `hpp` unchanged.
  - `it('prices a line without a stored cost at today\'s recipe cost')`: `soldOrder(now(), [$burger->id => 2])` → `hpp` = 4000.
  - `it('still adds shared ingredients per portion')`: reuse the oil setup of `OperatingCostTest` "menu cost breakdown" → shared 800 × qty added on top.
- [ ] **Step 2: Run** — expected FAIL on the extras test (today it counts 2000).
- [ ] **Step 3: Implement** — in the paid-lines query select `l.menu_item_id, l.qty, l.unit_cost, l.choice_ids` per line (not grouped), price nulls with `LineCost::of` (cache per `menu_item_id|choice_ids` key), keep `$byMenu` qty totals for shared ingredients and portions.
- [ ] **Step 4: Run** the file plus `tests/Feature/OperatingCostTest.php tests/Feature/DashboardCardsTest.php tests/Feature/Insights` — expected PASS.
- [ ] **Step 5: Commit** `feat(costs): report HPP from each line's stored cost, extras included`.

### Task 3: Backfill existing lines

**Files:**
- Create: `database/migrations/2026_12_22_000004_backfill_order_line_unit_cost.php`
- Test: `tests/Feature/LineCostTest.php` (append)

**Interfaces:**
- Consumes: `LineCost::of` (Task 1).

- [ ] **Step 1: Write the failing test** `it('backfills lines that have no cost yet, once')`: insert two lines via `DB::table` (one with Extra cheese in `choice_ids`), run the migration's `up()` (`(require $path)->up()`) → 2000 and 5000; set one to 1234 and run again → stays 1234 (only `whereNull`).
- [ ] **Step 2: Run** — expected FAIL (migration missing).
- [ ] **Step 3: Implement** `up()`: `OrderLine::whereNull('unit_cost')->whereNotNull('menu_item_id')->with('menuItem')->chunkById(500, …)` and `update` each with `LineCost::of`, memoised per item + sorted choice ids; `down()` does nothing (the column migration owns the column).
- [ ] **Step 4: Run** — expected PASS.
- [ ] **Step 5: Commit** `chore(costs): backfill order line costs at today's recipe cost`.

### Task 4: Edit item shows what each choice costs

**Files:**
- Modify: `resources/js/pages/menu/index.tsx` (option choice block, ~lines 451-468; `LineRows`)
- Test: `tests/Browser/MenuOptionCostTest.php`

**Interfaces:**
- Consumes: existing `lineCost(l, catalog)` and `LineRows` `showCost` prop.

- [ ] **Step 1: Write the failing browser test** (DemoSeeder; Owner `hendra`; set Cheese avg_cost so one slice = Rp 2.300 and give Cheese Burger's "Extra cheese" choice +5.000 with recipe +1 Cheese): open the item, assert per choice `Extra cost Rp 2.300 · margin 54%`; a free choice that adds an ingredient shows the margin in `text-destructive`; a choice that removes an ingredient shows `Extra cost −Rp …`. Run at 375, 800 and 1440 with no horizontal overflow.
- [ ] **Step 2: Run** `npx vite build && php -d memory_limit=2G vendor/bin/pest tests/Browser/MenuOptionCostTest.php` — expected FAIL.
- [ ] **Step 3: Implement** — pass `showCost` to the choice's `LineRows`; under it one caption line: `Extra cost {formatRupiah(extra)}` and, when `price_delta > 0`, ` · margin {round((delta − extra) / delta × 100)}%`; destructive tone when `delta − extra < 0`. Shown only when the sheet already shows the recipe cost.
- [ ] **Step 4: Run** the test, then `tests/Browser/Fidelity` menu cases — expected PASS (no new masks).
- [ ] **Step 5: Commit** `feat(menu): show each option choice's extra cost and margin`.

### Task 5: Bundle form counts required option costs

**Files:**
- Modify: `app/Http/Controllers/MenuItemController.php` (catalog entry)
- Modify: `resources/js/components/menu/bundle-list.tsx` (`CatalogItem`, `figures`)
- Modify: `resources/js/components/menu/bundle-form.tsx` (HPP figure as a range)
- Test: `tests/Feature/OperatingCostTest.php` (append), `tests/Browser/BundleCostTest.php` (append)

**Interfaces:**
- Produces: catalog entries gain `option_cost: [int, int]` — extra cost of the item's **required** option groups (`min_select ≥ 1`, the only ones a bundle asks for): per group the `min_select` cheapest / dearest active choices by `LineCost`-style recipe cost; `[0, 0]` without required groups; `null` whenever `cost` is null.
- Consumes: `figures()` from the bundle calculator (merged before this plan).

- [ ] **Step 1: Write the failing tests:** Feature — Iced Orange with required "Temperature" (Iced +1 Ice cube at 500, Warm +0) → catalog `option_cost` `[0, 500]`. Browser — a bundle with Iced Orange fixed shows `Cost (HPP)` as a range `Rp X – Rp X+500` and the margin/net ranges widen accordingly.
- [ ] **Step 2: Run** — expected FAIL.
- [ ] **Step 3: Implement** — server adds `option_cost`; `figures()` adds `option_cost[0]` to the best case and `option_cost[1]` to the worst case for fixed items (× qty) and for each group option (× pick); the HPP figure uses the same `range()` helper as margin.
- [ ] **Step 4: Run** both tests plus `tests/Feature/BundleTest.php tests/Browser/BundleFlowTest.php` — expected PASS.
- [ ] **Step 5: Commit** `feat(bundles): count required option costs in the bundle figures`.
- [ ] **Step 6 (user, 22 Dec): Guest saves per pick.** Test first (browser): bundle 40.000 = Nasi Goreng 30.000 + "Minuman" pick 1 of Es Teh 8.000 (+0) / Orange Juice 15.000 (+5.000) → `Guest saves` shows `−Rp 2.000 – Rp 0` and the warning `With Es Teh the bundle costs more than buying the items separately.` (destructive); at 35.000 → `Rp 3.000 – Rp 5.000`, no warning. Implement in `figures()`: per pick case, normal = Σ fixed item prices × qty + chosen option's menu price × pick; paid = price + upcharge × pick; saves = normal − paid; range over the cheapest/dearest saving pick per group; the warning names the first option whose saving is below 0 (one line). The list table's Guest saves column keeps the average. Commit `feat(bundles): guest saves per pick, warn when a pick costs more than buying separately`.

### Finish

- [ ] Full suites serially (Feature + Unit, then Browser), PR into `development`, merge when green (standing permission).
- [ ] Tell the user: Dashboard/Insights profit may drop a little where extras sell often; old sales were backfilled at today's ingredient cost.
