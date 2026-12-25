# Revisions Batch 3 (Stock & Profit) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship three changes:
- shared ingredients (frying oil, mineral water) can also be used per portion in recipes, from one stock;
- stock count differences get their reason while counting;
- the Dashboard shows Gross profit today and Net profit today, with the portions still needed to cover today's operating costs.

**Architecture:**
- R6 removes three guards and shows a "Shared" label. Stock deduction, sold-out checks and line costs already work from recipe lines, so a shared ingredient in a recipe is deducted per portion. Replace keeps taking one batch.
- R14 extends the opname count save to carry reasons.
- R1 reshapes the Dashboard `profit` card data. Operating costs come from `CostBreakdown::operating()`, which Batch 4 (R11) reimplements, so no figure here hardcodes the cost source.

**Tech Stack:** Laravel 12, Inertia React/TS, Pest 4 (+ browser).

**Spec:** `docs/revisi/2026-12-25-revisi.md` (Batch 3: R1, R6, R14).

## Global Constraints

- UI copy in English, exactly as quoted. Responsive at 375 / 744–800 / 1024 / 1440.
- Fidelity tests stay ≤ 1% with no new masks. The Dashboard fidelity already swaps the cards row for the design's banner (`hideCards` in `DashboardFidelityTest`); keep that working.
- Tests run serially; run `npx vite build` before browser tests. No AI attribution in commits.
- R1 decisions:
  - Net profit today **always** subtracts today's share of operating costs. Remove the "month covered" rule of PR #69.
  - The portions target uses the **average gross profit per portion over the last 30 days**.
- R6: Undo for Replace (10 minutes) is unchanged.

## Review Focus

- No sales in the last 30 days (new outlet): the target line must not divide by zero. Show "Not enough sales yet to estimate portions" (Task 3 test).
- Today's gross already above today's share: the card shows "Today's operating costs are covered" and never a negative "Need −3 more portions" (Task 3 test).
- A menu whose recipe uses frying oil 15 ml while the oil stock is 10 ml: that menu is sold out, but French Fries (linked for cycle cost only) stays orderable (Task 1 test).
- An opname line counted equal to the system stock has no reason box, and a reason picked then made equal again is cleared (Task 2 test).
- Making an ingredient shared while recipes use it: allowed, with an info line instead of an error (Task 1 test).

---

### Task 1: Shared ingredients usable per portion in recipes (R6)

**Files:**
- Modify: `app/Http/Controllers/MenuItemController.php`:
  - ~line 98: drop `whereNull('shared_batch_qty')` and add `'shared' => $i->shared_batch_qty !== null`;
  - ~lines 170-173: remove the "Made shared while this item was archived" refusal;
  - ~lines 262-264: remove the per-line "Shared ingredients are costed by cycle" error.
- Modify: `app/Http/Controllers/IngredientController.php` ~lines 188-189: replace the `shared_batch_qty` validation error with nothing, and return `also_in_recipes: string[]` in the edit props. The delete guard at ~line 108 stays.
- Modify: `resources/js/pages/menu/index.tsx` (Combobox option label: append " · Shared"; when a shared ingredient is picked, a caption under the row: "Only what this dish uses up, e.g. for sautéing. Oil reused in the fryer is counted when you tap Replace.")
- Modify: `resources/js/pages/ingredients/index.tsx` (the shared section shows, when `also_in_recipes` is not empty: "Also used per portion in: {names}. Each portion takes its recipe amount from stock; Replace takes one batch.")
- Test: `tests/Feature/OperatingCostTest.php` or `tests/Feature/SharedCostsTest.php` (append), `tests/Browser/MenuOptionCostTest.php` or a new `tests/Browser/SharedInRecipeTest.php`

**Interfaces:** none new.

- [ ] **Step 1: Write the failing tests:**
  - Feature `it('lets a shared ingredient be used per portion and deducts both ways')`:
    1. Frying oil shared, batch 5000 ml, stock 25000. Nasi Goreng's recipe has oil 15 ml; French Fries is linked as a shared menu.
    2. Save the recipe → no error.
    3. Sell 40 Nasi Goreng → stock 24400. Replace → stock 19400.
    4. With stock 10 ml, Nasi Goreng is sold out (`Availability::soldOutItemIds`) but French Fries is not.
  - Feature `it('makes an ingredient shared while recipes use it')`: Air mineral is in Jus Alpukat's recipe. Updating it with `shared_batch_qty` 19000 → no validation error, and the edit props `also_in_recipes` = ["Jus Alpukat"].
  - Browser at 1440 and 375: the recipe combobox lists "Frying oil · Shared", and picking it shows the caption.
- [ ] **Step 2: Run.** Expected: FAIL (validation refuses).
- [ ] **Step 3: Implement** as listed in Files. Check `LineCost::of`, which already counts recipe lines (oil included) in `unit_cost`, and `CostBreakdown::hpp`, which adds the shared cycle share only for linked menus. No change is expected; add one assertion that Nasi Goreng's line cost includes 15 ml × oil cost.
- [ ] **Step 4: Run** the tests, plus `tests/Feature/SharedCostsTest.php tests/Feature/LineCostTest.php tests/Feature/IngredientTest.php` (update any test that asserted the removed errors to assert the new behaviour). Expected: PASS.
- [ ] **Step 5: Commit** `feat(stock): a shared ingredient can also be used per portion in recipes`.

### Task 2: Reasons while counting (R14)

**Files:**
- Modify: `app/Http/Controllers/OpnameController.php` (`update`: accept `reasons` keyed by line id, validated with `ParameterValue::rule('opname_reason')` and nullable; store `reason` on lines; clear it when counted equals system)
- Modify: `resources/js/pages/stock-opname/count.tsx` (a reason `Combobox` per line when `counted !== system`, placeholder "Why is it different?", options from the `reasons` prop, which `show`/`count` must pass as `review` does today)
- Modify: `resources/js/pages/stock-opname/review.tsx` (prefill from the saved reason; still editable)
- Test: `tests/Feature/OpnameTest.php` (append), `tests/Browser/OpnameCountTest.php` (create or append)

**Interfaces:**
- Produces: `PUT /stock-opname/{opname}` body `reasons: { [lineId]: string|null }`, alongside today's counts.

- [ ] **Step 1: Write the failing tests:**
  - Feature `it('saves a reason with the count and carries it to approval')`: count Beans 4 vs system 5 with reason "Spilled" → line reason "Spilled"; approve without reasons → the posted movement note includes "Spilled". Count equal with a reason → reason null. An unknown reason → 422.
  - Browser at 375 and 1024: typing a different count shows the "Reason" combobox with the placeholder "Why is it different?"; making it equal hides it.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Approval keeps today's `reasons` override; a missing override uses the saved line reason.
- [ ] **Step 4: Run** the tests plus `tests/Browser/Fidelity` opname cases (the fidelity seed counts may differ from system: if the new combobox appears, mark it `data-fidelity-hide`, with the reason `R14`). Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(opname): pick the reason while counting`.

### Task 3: Gross and Net profit today with a daily portions target (R1)

**Files:**
- Modify: `app/Http/Controllers/DashboardController.php` (`cards()` `profit` block, ~lines 102-110)
- Modify: `resources/js/pages/dashboard.tsx` (`Cards.profit` type ~line 49; the cards ~lines 233-241; the grid becomes 4 cards on xl when profit is present)
- Test: `tests/Feature/DashboardCardsTest.php` (replace the PR #69 test), `tests/Browser/DashboardCardsTest.php` (append)

**Interfaces:**
- Produces: `profit: { gross: int|null, net: int|null, operating_today: int, need_portions: int|null, per_portion: int|null, sold: int, break_even: int|null }`, all for the business day.
  - `per_portion` = intdiv(gross of the last 30 business days, portions of those days), or null when there are no portions.
  - `need_portions` = ceil((operating_today − gross) / per_portion) when gross < operating_today and per_portion > 0; 0 when gross ≥ operating_today; null when per_portion is null.

- [ ] **Step 1: Write the failing tests** (Feature, clock 2026-12-10 12:00, operating 3.100.000 a month, i.e. 100.000 a day):
  - `it('shows today\'s gross and net, and the portions still needed')`: 30-day history of 300 portions at 20.000 gross each (`per_portion` 20.000); today 1 portion of 20.000 gross → `gross` 20.000, `net` −80.000, `need_portions` 4.
  - `it('says today\'s costs are covered once gross passes the share')`: today gross 120.000 → `need_portions` 0, `net` 20.000.
  - `it('does not estimate portions without sales history')`: no portions in 30 days → `per_portion` null, `need_portions` null.
  - Browser at 375, 1024, 1440:
    - "Gross profit today" and "Net profit today" are two cards.
    - The Net card shows "Need 4 more portions to cover today's operating costs" / "Today's operating costs are covered" / "Not enough sales yet to estimate portions".
    - A small line shows "This month: break-even reached" when `sold >= break_even`, else "This month: {sold} of {break_even} portions to break even".
    - No horizontal overflow.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Use `CostBreakdown::forPeriod` for today and for the 30-day window, and `CostBreakdown::operating()` for today's share (`forPeriod($today,$today)['operating']`). Remove `covered`.
- [ ] **Step 4: Run** the tests plus `tests/Browser/Fidelity/DashboardFidelityTest.php` and `tests/Feature/DashboardTest.php`. Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(dashboard): gross and net profit today with the portions still needed`.

### Finish

- [ ] Run the full suites serially. Open a PR into `development` and merge when green.
