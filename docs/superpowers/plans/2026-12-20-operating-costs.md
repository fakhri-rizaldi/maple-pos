# Operating costs & shared ingredients in HPP Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Menu HPP includes shared ingredients replaced by cycle (e.g. frying oil), and the Owner sees overhead from monthly operating costs, net profit and break-even.

**Architecture:** Additive tables for operating costs, shared-ingredient settings and replacements. Two services compute on read: `SharedCosts` (cycles → per-portion cost) and `CostBreakdown` (per menu item, per period). Stock moves only through `StockLedger` with a new movement type `shared_replace`. Owner-only views gated by a new permission.

**Tech Stack:** Laravel 12, Inertia React/TS, Tailwind v4, Pest 4 (+ browser).

**Spec:** docs/superpowers/specs/2026-12-20-operating-costs-design.md (approved 2026-12-20; equal split per portion).

## Global Constraints
- Branch `feat/operating-costs` from `development` (after R6 stage 3 merges). No AI attribution lines in commits. Do not push.
- Migrations additive; never migrate/seed the dev DB. Stock only via `StockLedger`; overhead never written to stock or recipes.
- Computed on read; past orders/payments never change. Existing Insights margin cards keep using recipe cost only.
- Net sales = subtotal − discounts, before tax and service (reuse the existing Insights definition).
- Permissions: `costs.manage` (Owner) for operating costs, shared-ingredient settings, breakdown and profit views; `stock.replace_shared` (Dapur + Owner) for the Replace action.
- UI copy English. Tests serial `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`; `npx vite build` before browser tests. Fidelity limit unchanged (1440 green, no new masks unless a new element sits on an existing fidelity screen — then hide it in the test with reason "Operating costs").
- Touch targets ≥40 px below 1280 on new kitchen controls (reuse `pos-touch`).

## Review Focus
1. Zero / very low sales → no division by zero; "—" shown.
2. Accidental Replace tap → undo within 10 min restores stock exactly once and merges the cycle.
3. A shared ingredient never reaches a recipe and never charges non-linked menus.
4. Period proration of monthly costs for partial months and cost entries starting/ending mid-period.
5. Bundles: linked component units count as portions.

---

### Task 1: Data, permissions, settings UI (reviewed)
**Files:** migrations `create_operating_costs_table` (id, name, category enum rent|wages|electricity|gas|other, monthly_amount int, active_from date, active_until date nullable, timestamps), `add_shared_to_ingredients` (`shared_batch_qty` decimal nullable — non-null = shared by cycle), `create_shared_ingredient_menu_item` (ingredient_id, menu_item_id, unique pair), `create_shared_replacements` (id, ingredient_id, batch_qty decimal, unit_cost int, user_id, replaced_at, undone_at nullable, stock_movement_id); models `OperatingCost`, `SharedReplacement`; `PermissionSeeder` + additive migration granting `costs.manage` to Owner and `stock.replace_shared` to Dapur (Owner has all); controller `OperatingCostController` (index/store/update/destroy, `can:costs.manage`); page `resources/js/pages/costs/index.tsx` (nav item "Operating costs" under Reports, Owner only) with a table + sheet form (name, category, monthly amount Rp, active from, active until); ingredient sheet (`pages/ingredients/index.tsx`): "Shared by cycle" switch → batch size (in the base unit) + linked menu items multi-select (only with `costs.manage`); recipe ingredient picker excludes shared ingredients + server validation rejects them in recipes (`MenuItemController` rules).
- Tests: CRUD + 403 for Kasir/Dapur; ingredient marked shared with batch 5000 ml linked to Kentang/Ayam; adding a shared ingredient to a recipe → 422 "Shared ingredients are costed by cycle, not in recipes."; permissions seeded.
- Commit `feat(costs): operating costs and shared ingredient settings`.

### Task 2: Replace action and cycles (reviewed)
**Interfaces — Produces (`app/Services/SharedCosts.php`):**
- `replace(Ingredient $i, User $by): SharedReplacement` — requires shared; StockLedger move `−batch_qty` type `shared_replace` at avg cost (snapshot unit_cost, batch_qty); returns the row.
- `undo(SharedReplacement $r, User $by): void` — same user within 10 minutes, or any `costs.manage` user any time; writes a reversing movement once; sets `undone_at`; second call no-op.
- `cycles(Ingredient $i): Collection<array{from: Carbon, to: Carbon, cost: int, portions: int, per_portion: ?int, by: string, early: bool}>` — completed cycles between consecutive non-undone replacements, newest first; portions = qty of non-voided lines (bundle components counted) of linked menu items on orders created in [from, to) with status in pending|cooking|ready|served|picked_up, excluding lines of refunded payments; per_portion = intdiv(cost, portions) or null when 0; early = duration < 0.6 × average duration of the others.
- `perPortion(Ingredient $i): array{amount: int, cycles: int}` — average per_portion of the last 3 completed cycles with portions > 0 (`cycles` = how many were used; 0 → amount 0).
**Files:** service, `SharedReplacementController` (store `can:stock.replace_shared`, undo/destroy), KDS header button **"Replace oil"** generic label "Replace {ingredient}" (dropdown when several shared ingredients) with confirm and a toast offering **Undo** for 10 minutes; history page/section `pages/costs/shared.tsx` (per shared ingredient: cycles table with Early badge, Delete for Owner).
- Tests: two replaces + sales between → one cycle with correct portions/cost/per_portion; voided and refunded lines excluded; bundle component counted; undo within 10 min restores stock once (second undo no-op); undo after 10 min by Dapur → 403, by Owner → ok; perPortion with 1, 2, 4 cycles; zero-portion cycle ignored in the average; early flag.
- Commit `feat(costs): replace shared ingredients and cost cycles`.

### Task 3: Menu cost breakdown (reviewed)
**Interfaces — Produces (`app/Services/CostBreakdown.php`):**
- `forItem(MenuItem $m): array{recipe: int, shared: list<array{name: string, amount: int, cycles: int}>, hpp: int, hpp_pct: ?float, overhead: ?int, full: ?int, net: ?int}` — recipe = existing recipe cost (avg_cost × base qty / yield, as Insights Cards does); shared = `perPortion` of each linked shared ingredient; hpp = recipe + Σshared; overhead = intdiv(active monthly total, portions sold in the last 30 days) or null when 0 portions; full = hpp + overhead; net = price − full.
- Menu edit sheet: a **Cost** section (only `costs.manage`): rows Recipe ingredients · each shared ingredient ("from N cycles" or "not enough data") · **HPP** (with % of price) · Overhead per portion ("—" if null) · **Full cost** · **Net profit per portion** (red if negative).
- Tests: item with recipe 6.000 + oil (avg 800) → hpp 6.800; overhead with 30-day portions; zero portions → overhead null and "—" shown; non-linked drink has no oil row; Kasir doesn't receive the breakdown prop.
- Commit `feat(costs): menu cost breakdown with shared ingredients and overhead`.

### Task 4: Monthly profit on Insights (reviewed)
**Interfaces — Produces:** `CostBreakdown::forPeriod(Carbon $from, Carbon $to): array{net_sales: int, hpp: int, operating: int, net_profit: int, break_even_portions: ?int, portions: int}` — operating = Σ monthly_amount × days active in period ÷ days in that month (per calendar month segment); hpp = Σ over sold portions in the period (recipe cost at avg cost + shared perPortion); break_even = ceil(operating ÷ ((net_sales − hpp) ÷ portions)) or null when that margin ≤ 0 or portions 0.
- Insights page: a **Monthly profit** panel (only `costs.manage`) using the page's selected period: Net sales · HPP · Operating costs · **Net profit** · **Break-even: {n} portions** (or "—").
- Tests: proration (cost active from the 16th of a 30-day month → half in that month); period spanning two months; zero sales → break-even null; Kasir/Dapur don't get the panel props; existing Insights cards unchanged.
- Commit `feat(costs): monthly profit and break-even on Insights`.
