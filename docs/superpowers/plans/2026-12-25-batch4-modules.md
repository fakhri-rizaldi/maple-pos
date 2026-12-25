# Revisions Batch 4 (Larger Modules) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship four changes:
- Operating costs become a monthly Master Data module with category kinds (fixed, variable, salary per employee, depreciation);
- tax and service charge follow two settings (prices before or including tax, service taxed or not);
- discounts and the banner move to a new Promotions module, with one banner flow and discounts scoped to all items, categories or items;
- optional extras can be picked inside bundles.

**Architecture:** Each module is two or three tasks and can merge on its own; this batch may ship as up to four PRs, in this order:

| Order | Module | Design |
|---|---|---|
| 1 | R11 | Reshapes `operating_costs` behind the unchanged `CostBreakdown::operating(from, to)` / `monthly()` API, so the Dashboard, Insights and overhead follow without edits. |
| 2 | R16 | Extends `BillMath::quote` (PHP) and `quote` (`resources/js/lib/money.ts`) with two flags read from settings. Payments store the mode so old receipts stay exact. |
| 3 | R5 | Moves screens, and adds a discount scope with a category pivot. |
| 4 | R7 | Lets the bundle sheet send optional choices the server already prices. |

**Tech Stack:** Laravel 12, PostgreSQL, Inertia React/TS, Pest 4 (+ browser).

**Spec:** `docs/revisi/2026-12-25-revisi.md` (Batch 4: R5, R7, R11, R16).

## Global Constraints

- UI copy in English, exactly as quoted. Responsive at 375 / 744–800 / 1024 / 1440.
- Fidelity ≤ 1%, no new masks; FigCraft unchanged. Screens that move keep their markup, so their fidelity cases follow the new URL.
- Tests serial; `npx vite build` before browser tests. No AI attribution in commits.
- Money already stored (payments, receipts) never changes. A new setting applies to payments made after it is saved.
- R11:
  - Salary rows are visible only with `costs.manage` (the whole page already needs it).
  - Migrating old data: `rent` → Fixed "Rent"; `wages` → Salary row "Wages (all staff)"; `electricity` and `gas` → Variable categories with this month's amount; `other` → Fixed "Other".
  - A variable cost without an entry for a month uses its latest earlier entry.
- R16: defaults keep today's behaviour exactly: `tax_mode` = `exclusive`, `service_taxed` = true.
- R5:
  - Promotions sits in the sidebar under POS.
  - Discounts keep `master.menu`; Banner keeps `settings.banner`.
  - The bundle "Menu banner" checkbox and the automatic promo slides are removed.
  - Scope "Categories" and "All items" cover items added later.

## Review Focus

- R11, month boundaries: an operating cost changed on the 15th must not re-price the 1st–14th of that month. `operating(from, to)` sums each day at that day's month total ÷ days in month (Task 2 test).
- R16, inclusive prices with a 100% bill discount, and with rounding 500: totals stay ≥ 0, and the included tax is computed on what is actually paid (Task 3 test).
- R16, split bills: shares under inclusive mode add up to the bill total, with no rupiah lost (Task 3 test).
- R5: a menu item added after a "Categories: Drinks" discount was saved gets the promo on POS and QR (Task 5 test).
- R7: a bundle extra that is sold out (its ingredient is out) is disabled in the bundle sheet, and an order sending it anyway is refused (Task 7 test).

---

### Task 1: Operating costs data model (R11)

**Files:**
- Create: `database/migrations/2026_12_25_000002_monthly_operating_costs.php`:
  - `operating_cost_categories`: id, name(60), kind enum `fixed|variable|salary|depreciation`, sort.
  - `operating_costs` columns:
    - add `category_id` FK and `user_id` nullable FK (staff);
    - add `role_label` string(40) nullable (non-staff job title) and `asset_value` bigint nullable;
    - add `life_months` smallint nullable;
    - keep `name`, `monthly_amount`, `active_from`, `active_until`;
    - drop the old `category` string after migrating.
  - `operating_cost_months`: id, operating_cost_id FK, `month` date (first day), `amount` bigint, unique(operating_cost_id, month).
  - Migrate the old rows as in Global Constraints.
- Create: `app/Models/OperatingCostCategory.php`, `app/Models/OperatingCostMonth.php`
- Modify: `app/Models/OperatingCost.php` (drop `CATEGORIES`; add `monthAmount(CarbonImmutable $month): int`), `app/Services/CostBreakdown.php` (`operating()` and `monthly()` over `monthAmount`)
- Test: `tests/Feature/OperatingCostTest.php` (rework)

**Interfaces:**
- Produces: `OperatingCost::monthAmount(CarbonImmutable $month): int`:
  - fixed and salary → `monthly_amount` when active in that month;
  - variable → that month's entry, else the latest earlier entry, else 0;
  - depreciation → `intdiv(asset_value, life_months)` for the `life_months` months starting at `active_from`.
- `CostBreakdown::operating($from, $to)` = Σ over days of (Σ `monthAmount`(month of day) ÷ days in that month), rounded once at the end. `monthly()` = the current month's total.

- [ ] **Step 1: Write the failing tests:**
  - `it('totals a month from fixed, variable, salary and depreciation costs')`: Rent fixed 8.000.000; Gas variable (Nov 1.200.000, no Dec entry); Tazrin salary 4.000.000; Kompor 12.000.000 / 24 months from 2026-01-01 → December total 13.700.000 (Gas carries Nov). In 2028-01 the Kompor is gone.
  - `it('migrates old operating costs into categories')`: run the migration against seeded old rows → kinds and names as in Global Constraints, and the December total is unchanged.
  - `it('prorates each day at its own month')`: a cost that changes from December to January → `operating(2026-12-31, 2027-01-01)` = Dec/31 + Jan/31.
- [ ] **Step 2: Run** `php -d memory_limit=2G vendor/bin/pest tests/Feature/OperatingCostTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** the migration, models and `CostBreakdown`.
- [ ] **Step 4: Run** the file plus `tests/Feature/DashboardCardsTest.php tests/Feature/Insights tests/Feature/LineCostTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(costs): monthly operating costs with category kinds`.

### Task 2: Operating costs screen in Master Data (R11)

**Files:**
- Modify: `routes/web.php` (move `reports/costs*` to `operating-costs*` under the master data group, still `can:costs.manage`; `reports/costs` redirects to `/operating-costs`), sidebar nav (Master Data → Operating costs; remove it from Reports), `resources/js/pages/costs/index.tsx` and `costs/shared.tsx` links
- Modify: `app/Http/Controllers/OperatingCostController.php` (CRUD for categories, costs per kind, month entries, salary rows)
- Test: `tests/Feature/OperatingCostTest.php` (append), `tests/Browser/OperatingCostsTest.php` (create)

**Interfaces:**
- Consumes: Task 1 models.
- Produces: page props `categories[]` (with kind), `costs[]` (by category, with `month_amount` for the viewed month), `month` (YYYY-MM, switchable), `staff[]` (id, name, role) for "Pick a staff member".

- [ ] **Step 1: Write the failing tests:**
  - Feature: CRUD for a category (name and kind; deleting a category in use → 422 "Move or delete its costs first").
  - Feature: salary rows are added from staff (user_id) or as non-staff (name and role_label). A variable month amount is set for 2026-12. Kasir → 403.
  - Browser at 375 and 1440:
    - Master Data shows "Operating costs" and Reports no longer does.
    - Category kinds show their fields: Fixed → "Monthly amount"; Variable → "Amount for {Month}" with last month's amount as placeholder; Salary → the employee list with "+ Add employee" (choices "Pick a staff member" / "Someone without a POS account"), edit, delete, and "Total salaries"; Depreciation → "Asset value" and "Useful life (months)", showing "Rp {x} a month".
    - The page total for the month matches the Feature total.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests plus `tests/Browser/Fidelity` cost cases. Moved screens: update their URL in the fidelity tests; for the new kind fields the design does not draw, put the design markup back or hide with `data-fidelity-hide`, with the reason `R11`. Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(costs): operating costs move to Master Data, monthly, salary per employee`.

### Task 3: Tax and service charge settings (R16)

**Files:**
- Create: `database/migrations/2026_12_25_000003_add_tax_mode_to_payments.php` (`payments.tax_included` boolean default false)
- Modify:
  - `app/Services/BillMath.php` (`quote(..., bool $taxIncluded = false, bool $serviceTaxed = true)`);
  - `resources/js/lib/money.ts` (`quote` rates gain `tax_included?: boolean; service_taxed?: boolean`);
  - every caller: `app/Services/PaymentService.php`, `app/Http/Controllers/OrderHistoryController.php`, the `rates` props in `PosController` and `OrderHistoryController`;
  - `SettingController` (keys `tax_included`, `service_taxed`, validated boolean, defaults false / true in the settings seeder/defaults);
  - Settings page "Tax & service charge" section (two toggles: "Menu prices: Before tax | Include tax", "Service charge: Taxed | Not taxed", plus a live example for a Rp 100.000 bill);
  - `ReceiptController` + `receipt-paper.tsx` + `escpos.ts` (when `tax_included`: line "PPN {rate}% included" with the amount, and no tax added to the total).
- Test: `tests/Unit/BillMathTest.php` (create or append), `tests/Feature/PaymentTest.php` (append), `tests/Browser/SettingsTaxTest.php` (create)

**Interfaces:**
- Produces: `BillMath::quote` returns the same keys. With `$taxIncluded`, `tax` is the tax contained in the goods (`intdiv(after * rate, 100 + rate)`) and is **not** added to `total`. The service base is `after − tax` (the pro-rata dine-in share of it). With `$serviceTaxed`, tax on service = `intdiv(service * rate, 100)` is added to `tax` and `total`. Without it, service is untaxed.
- `payments.tax_included` records the mode used.

- [ ] **Step 1: Write the failing tests** (Unit, subtotal 100.000, service 5%, tax 11%, no rounding):
  - exclusive + taxed → service 5.000, tax 11.550, total 116.550 (today's behaviour);
  - exclusive + not taxed → tax 11.000, total 116.000;
  - inclusive + taxed → goods tax 9.909, service on 90.091 = 4.504, tax on service 495, total 100.000 + 4.504 + 495 = 104.999;
  - inclusive + not taxed → total 104.504.
  - A 100% bill discount in inclusive mode → total 0, tax 0. Rounding 500 still applies to the total.
  - Feature: a payment made after switching to inclusive stores `tax_included` true, and its receipt shows "PPN 11% included". An older payment's receipt is unchanged.
  - Split: 3 equal shares under inclusive mode add up to the bill total.
  - Browser: Settings shows both toggles and the example updates live (Include tax + Taxed → "Total Rp 104.999").
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** PHP and TS `quote` identically (keep one shared fixture of cases in both test suites), then the callers, settings, receipt and ESC/POS.
- [ ] **Step 4: Run** the tests plus `tests/Feature/PaymentTest.php tests/Feature/RefundTest.php tests/Feature/SplitBillTest.php tests/Browser/Fidelity` payment/receipt cases (defaults unchanged → identical). Expected: PASS.
- [ ] **Step 5: Commit** `feat(settings): menu prices before or including tax; service taxed or not`.

### Task 4: Promotions module (R5)

**Files:**
- Create: `app/Http/Controllers/PromotionController.php` (index: tabs `discounts` (needs `master.menu`) and `banner` (needs `settings.banner`); 403 when the user has neither) and `resources/js/pages/promotions/index.tsx` (reuses `DiscountList` from `resources/js/components/menu/discount-list.tsx` and `BannerSection` from `resources/js/components/settings/banner-section.tsx`)
- Modify:
  - `routes/web.php` (`GET /promotions`; old URLs `/menu?view=discounts` and the Settings banner anchor redirect to `/promotions?tab=…`);
  - sidebar nav (Promotions under POS, shown when the user may open either tab);
  - `resources/js/pages/menu/index.tsx` (drop the Discounts tab);
  - `resources/js/pages/settings/index.tsx` (drop the banner section ~line 62).
- Test: `tests/Feature/PromotionTest.php` (create), `tests/Browser/PromotionsTest.php` (create)

**Interfaces:**
- Produces: `/promotions?tab=discounts|banner`.

- [ ] **Step 1: Write the failing tests:**
  - Feature: Owner sees both tabs. A user with only `master.menu` sees Discounts only. A user with only `settings.banner` sees Banner only. Kasir → 403. The old URLs redirect.
  - Browser at 375 and 1440: the sidebar shows Promotions under POS. Menu List has no Discounts tab, Settings has no Menu banner section, and creating a discount works from Promotions.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests plus fidelity menu/settings/discount cases (moved screens: point their tests at `/promotions`). Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(promotions): discounts and banner move to Promotions`.

### Task 5: Discount scope — all items, categories, items (R5)

**Files:**
- Create: `database/migrations/2026_12_25_000004_add_scope_to_menu_discounts.php` (`menu_discounts.scope` enum `all|categories|items` default `items`; pivot `menu_discount_category`)
- Modify:
  - `app/Models/MenuDiscount.php` (`categories()` relation; `covers(MenuItem $item): bool`);
  - `app/Services/MenuDiscounts.php` (every place that reads `items` to match a line uses `covers()`: `active()` eager-loads categories, and the best-promo lookup);
  - `app/Http/Controllers/MenuDiscountController.php` (validate `scope`; `category_ids` required for categories; `menu_item_ids` required for items);
  - `resources/js/components/menu/discount-form.tsx` (the `SegmentedToggle` "Applies to" `All items | Categories | Items`; Categories shows category checkboxes; Items keeps today's list; the caption counts the items covered now);
  - the promos the POS/QR receive per item (`MenuItemController` / `GuestOrderController` `promos[$id]`) resolve through `covers()`.
- Test: `tests/Feature/MenuDiscountTest.php` (append), `tests/Browser/PromotionsTest.php` (append)

**Interfaces:**
- Produces: `MenuDiscount::covers(MenuItem $item): bool` (all → true; categories → the item's category in the pivot; items → the item pivot).

- [ ] **Step 1: Write the failing tests:**
  - `it('applies a category discount to items added later')`: "Drinks 10%" scope categories [Drinks]; create a new drink afterwards → a POS order line of it gets `menu_discount_id`, and the QR menu lists the promo on it.
  - `it('applies an all-items discount')`.
  - Validation: categories without `category_ids` → 422.
  - Browser: the scope pill switches the picker, and the caption reads "{n} items covered".
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Existing discounts migrate as `items`, so nothing changes for them.
- [ ] **Step 4: Run** the tests plus `tests/Feature/GuestOrderTest.php tests/Feature/PaymentTest.php` (promo lock) and `tests/Feature/DashboardCardsTest.php` (promos card). Expected: PASS.
- [ ] **Step 5: Commit** `feat(promotions): discounts apply to all items, categories or items`.

### Task 6: One banner flow (R5)

**Files:**
- Modify: `app/Services/Banner.php` (`forGuest`: drop the automatic promo slides, ~lines 50-60), `resources/js/components/menu/bundle-form.tsx` (remove the "Menu banner" checkbox), `app/Http/Controllers/BundleController.php` (stop accepting `show_banner`; the column stays)
- Test: `tests/Feature/BannerTest.php` (update), `tests/Browser/BannerCarouselTest.php` (update)

- [ ] **Step 1: Write the failing tests:** with an active promo and no slides, the guest carousel is empty (no auto promo slide). The bundle form has no "Menu banner" checkbox. A slide made in Promotions → Banner shows on the QR menu.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests plus `tests/Browser/GuestBannerTest.php` (if present) and fidelity guest/banner cases. Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(promotions): banner slides come only from Promotions`.

### Task 7: Extras inside bundles (R7)

**Files:**
- Modify: `resources/js/components/bundle-sheet.tsx` (show optional groups of each fixed item and each picked option, collapsed under "Add extras"; required groups unchanged), `resources/js/lib/bundles.ts` (`bundleUnit` adds chosen extras' `price_delta`, and the payload already sends `choices`/`choice_ids`)
- Modify: `app/Services/Bundles.php` (`expand`: accept optional choices, refuse a sold-out or inactive one, and confirm the bundle line total = bundle price + upcharges + extras' deltas; adjust if deltas are only used for the share split today)
- Test: `tests/Feature/BundleTest.php` (append), `tests/Browser/BundleFlowTest.php` (append)

**Interfaces:**
- Consumes: `Availability` choice checks, as for plain lines.

- [ ] **Step 1: Write the failing tests:**
  - Feature `it('adds an optional extra inside a bundle')`: Game Night with Extra cheese (+5.000) on the pizza → order lines total 99.000 + 5.000. The pizza line carries the choice (kitchen ticket and receipt show it). Its `unit_cost` includes the cheese.
  - Feature: an extra whose ingredient is out of stock → 422.
  - Browser at 375 (QR) and 1440 (POS): "Add extras" opens and shows Extra cheese; picking it changes the Add button by +Rp 5.000.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests plus `tests/Browser/TabletPosTest.php tests/Browser/GuestSameOptionTest.php` and fidelity bundle cases. Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(bundles): pick optional extras inside a bundle`.

### Finish

- [ ] After each module (R11, R16, R5, R7), run the full suites serially, open a PR into `development`, and merge when green. Tell the user what moved (Operating costs → Master Data, Discounts/Banner → Promotions) and that the tax defaults are unchanged.
