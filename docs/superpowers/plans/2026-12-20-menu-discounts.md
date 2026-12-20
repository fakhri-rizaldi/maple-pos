# Menu discounts (scheduled promos) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** The Owner schedules promos on chosen menu items (Rp or %, dates, days, hours). The best active promo is stored on the order line when the item is ordered (POS or QR), shown on menu cards and in the cart, prefilled in the payment dialog, and reported apart from manual discounts.

**Architecture:** Additive tables `menu_discounts` + `menu_discount_item`, and `order_lines.menu_discount_id`. One service `MenuDiscounts` picks the promo and its rupiah. `OrderService::place` writes it into the existing `discount_type/discount_value/discount_amount` columns. From then on the stored rupiah is the truth: `PaymentService::pay` keeps it unless the cashier changes it, and splitting a line divides it. The schedule check moves out of `Bundles::available` into a shared `Schedule::matches`, so bundles and promos use the same rule.

**Tech Stack:** Laravel 12, Inertia React/TS, Tailwind v4, shadcn, Pest 4 (+ browser), PostgreSQL.

**Spec:** docs/superpowers/specs/2026-12-20-menu-discounts-design.md (approved 2026-12-20: order-time basis, prefilled and editable with `pos.discount`, the Rp/% toggle converts).

**Builder's calls (from "Left to the builder" / "reuse if simpler"):**
- Permission: **reuse `master.menu`** (Owner by default). This adds no Roles matrix row, so access fidelity stays as it is, and the Discounts tab follows the Items tab's gate.
- Schedule = the bundle shape (`days` json 1–7, `starts_at`/`ends_at` time, `starts_on`/`ends_on` date) and the bundle rule. That rule is wall-clock in `Setting::get('timezone')`: an overnight window (22:00–02:00) counts its after-midnight part as the day it started. It is not the business-day rule.
- Promo % is a whole number from 1 to 100. A promo in Rp is **per unit**, capped at the unit price. Both apply to the unit price including option deltas.
- Stored on a line: a % promo is `discount_type='percent'`, `discount_value=%`. An Rp promo is `discount_type='amount'`, `discount_value=discount_amount=min(value, unit)×qty`.
- Overlap: the largest line rupiah wins. A tie goes to the lowest promo id.
- A cashier who changes a promo field turns that line into a manual discount (`menu_discount_id` → null).
- A QR order is priced when the guest places it, not when the cashier accepts it.
- Delete a promo that is on past orders → it is switched off instead (same as bundles).

## Global Constraints
- Branch `feat/menu-discounts` from `development`, after the operating-costs batch merges. No AI attribution lines in commits. Do not push.
- Migrations additive only. Never run migrate:fresh/refresh/reset, db:wipe or db:seed on the dev DB. Docker: `docker compose up -d db`.
- Tests run serially: `php -d memory_limit=2G vendor/bin/pest <paths>`, never `--parallel`. Run `npx vite build` before browser tests.
- Money comes only from `BillMath`/`MenuDiscounts`. Request prices and discount amounts are never read. Client mirrors (`lib/money.ts`) are display only and must give the same rupiah.
- UI copy is English, exactly as quoted. Touch targets ≥40px below 1280 on the new surfaces (`pos-touch`); tablet 744px+.
- Screens at ≥1280 are unchanged: 1440 fidelity green, no new masks. Two intended additions:
  - The promo price and label on cards render **only when a promo is active**. Fidelity seeds have none, so they never show there.
  - The new **Discounts** tab is hidden in `MenuFidelityTest` by a script, reason "Menu discounts: third tab not in the design".
- The Discounts screen has no design reference in `docs/design/1x`, so it gets **no fidelity test**. Its styling follows `bundle-list.tsx` / `bundle-form.tsx`.

## Review Focus
1. **The price is fixed at order time.** A promo that ends (or starts) between ordering and payment does not change a line. Pinned in Tasks 1/2.
2. **Guest QR = POS = payment.** For one order, the guest "My orders" line amounts and total equal the POS card total and the payment dialog's line amounts, to the rupiah. All come from `qty×unit_price − discount_amount`. Pinned in Task 2.
3. **No rounding drift.** Switching Rp↔% back and forth sends the original `{type, value}`, so the stored amount is unchanged. Only an edited field sends a new value. Pinned in Task 5.
4. **Crafted payload.** A cashier without `pos.discount` gets 403 for any line entry that differs from the stored promo (cleared, lowered, raised) or for a bill discount. Sending the stored promo unchanged, or leaving the line out, still pays. Pinned in Task 2.
5. **Overlaps and bundles.** Two matching promos → the largest rupiah for that line's actual unit price. Bundle lines never get a promo. Pinned in Task 1.
6. **The promo is counted once.**
   - Splitting units (`split_from_id`, by payment or partial void) divides `discount_amount` with `intdiv(d×n, qty)` and the remainder, so the parts add up to the original.
   - A refunded or voided line is not counted twice in the report.
   - Pinned in Tasks 2/6.

---

### Task 1: Data, schedule, promo applied at order time (reviewed)
**Files:**
- Migrations:
  - `create_menu_discounts_table`: id, name string(60), type enum percent|amount, value unsignedInteger, days json, starts_at time nullable, ends_at time nullable, starts_on date nullable, ends_on date nullable, is_active bool default true, timestamps.
  - `create_menu_discount_item_table`: menu_discount_id FK cascade, menu_item_id FK cascade, unique pair.
  - `add_menu_discount_id_to_order_lines`: `foreignId('menu_discount_id')->nullable()->constrained()->restrictOnDelete()`.
- Model `app/Models/MenuDiscount.php`: fillable as columns; casts `days` array, `value` int, `is_active` bool; `items()` belongsToMany MenuItem; `isReferenced()` as `Bundle`.
- `OrderLine`: cast `menu_discount_id` int; `menuDiscount()` belongsTo.
- New `app/Services/Schedule.php`.
- `app/Services/Bundles.php` (`available` :85-104 → calls `Schedule::matches`).
- New `app/Services/MenuDiscounts.php`.
- `app/Services/OrderService.php`:
  - `place` :78-80: after `$lines = …priceLine…`, apply promos.
  - `voidLocked` :326-331: partial copy.
  - New `splitLine`.
- `app/Services/PaymentService.php` (`takeUnits` :221-229 → `OrderService::splitLine`).
- Tests: `tests/Unit/ScheduleTest.php`, `tests/Feature/MenuDiscountApplyTest.php`.

**Interfaces — Produces:**
- `Schedule::matches(Model $m, ?CarbonImmutable $at = null): bool` — the schedule half of today's `Bundles::available`, unchanged in behaviour. `Bundles::available` keeps its own `is_active`/`show_$channel` check, then delegates.
- `MenuDiscounts::active(?CarbonImmutable $at = null): Collection<MenuDiscount>` — `is_active` and `Schedule::matches`, with `items:id` loaded.
- `MenuDiscounts::amount(string $type, int $value, int $unitPrice, int $qty): int` — percent `intdiv($unitPrice*$qty*$value, 100)` (same as `BillMath::lineDiscount`); amount `min($value, $unitPrice) * $qty`.
- `MenuDiscounts::apply(array $line, Collection $active): array` — returns `$line` unchanged when it has `bundle_id` or no promo covers `menu_item_id`. Otherwise it adds `menu_discount_id`, `discount_type`, `discount_value`, `discount_amount` for the largest amount (tie → lowest id).
- `MenuDiscounts::forMenu(): array<int, list<array{id: int, name: string, type: string, value: int}>>` — active promos keyed by menu item id, for cards.
- `OrderService::splitLine(OrderLine $l, int $n): OrderLine`
  - Replicates the line with qty `$n` and `split_from_id` = root. The copy's `discount_amount` = `intdiv(d×n, qty)`; the original keeps the rest.
  - For type `amount`, `discount_value` follows `discount_amount` on both lines.
  - Saves both and returns the copy. Callers hold the locks.
  - `takeUnits` and `voidLocked`'s partial path use it instead of their own `replicate()`.

- In `place()`, read `$active = MenuDiscounts::active()` once per order, inside the transaction, at `now()`.
- Tests:
  - Schedule: inside and outside the hours; an overnight window at 01:00 counts the previous day; days of the week; first/last day; all day. Bundle availability tests stay green.
  - 20% on Iced Tea (12.000) × 2 → line `percent`/20/4.800 and `menu_discount_id` set.
  - Rp 5.000 on an item priced 4.000 → amount 4.000 × qty.
  - With options: the promo applies to price + deltas.
  - Overlap: 10% and Rp 3.000 on 25.000 → Rp 3.000 wins (3.000 > 2.500). On 40.000 → 10% wins.
  - A bundle containing the item → no promo.
  - Outside the window → no promo. An inactive promo → none.
  - A QR order placed in the window and accepted after it ends keeps its promo.
  - A promo created after the order → the line is unchanged.
  - `splitLine` on qty 3 with d 4.800, n 1 → 1.600 / 3.200. On d 1.000, qty 3, n 1 → 333 / 667, sum unchanged.
- Commit `feat(menu): scheduled promos applied to order lines`.

### Task 2: Payment keeps the stored promo; payloads carry it (reviewed)
**Files:**
- `app/Services/PaymentService.php`: `pay` :35-82, `guardGuest` :254-272.
- `app/Http/Controllers/PosController.php`: `card` :104-118, eager load `lines.menuDiscount`.
- `app/Http/Controllers/Guest/GuestOrderController.php`: `show` :117, `myOrders` :132-133.
- `resources/js/types/pos.ts`: `OrderCardLine` + `discount_type`, `discount_value`, `discount_amount`, `promo: string | null`.
- Tests: `tests/Feature/PaymentTest.php` (new cases) and `tests/Feature/GuestOrderTest.php` (new cases).

- `pay()` rule per paying line, with `$d = $lineDiscounts[$l->id] ?? null`:
  - **unchanged** = `$d === null`, or the stored `(discount_type, discount_value)` equals `($d['type'] if value≠0 else null, $d['value'])`. The stored amount is kept and not recomputed.
  - **changed** = otherwise. Recompute with `BillMath::lineDiscount` and set `menu_discount_id = null`.
  - `$discounted` = a bill discount ≠ 0, or any changed line. Decide it after the lines are locked: throw `AuthorizationException('You cannot give discounts')` without `pos.discount`.
  - The split guard ("No discounts once the bill is split: give them before splitting") uses the same `$discounted`. Split payments therefore pay promo lines at their stored share.
- Card line payload: `discount_type`, `discount_value`, `discount_amount`, `promo` (name or null). Card `total` = Σ(qty×unit_price − discount_amount).
- Guest `show`/`myOrders` lines + `discount_amount`. The guest order `total` subtracts it. `components/guest/my-orders.tsx` and `pages/guest/status.tsx` show `qty×unit_price − discount_amount` per line.
- Tests:
  - Promo line paid with `line_discounts: []` → the stored 4.800 is kept. `payments.subtotal` = amount − 4.800.
  - The promo is switched off (or its window passes, `Carbon::setTestNow`) between order and payment → the same totals.
  - A Kasir without `pos.discount`:
    - sending `{type:'percent', value:20}` (the stored value) → 200;
    - sending `{type:null, value:0}`, `{type:'percent', value:30}` or a bill discount → 403, line unchanged.
  - With `pos.discount`: clearing → discount 0 and `menu_discount_id` null. Changing to Rp 1.000 → manual.
  - Split by item paying 1 of 3 units of a promo line → this guest pays share 1.600. The remaining line has 3.200 and pays the rest. Σ discounts = 4.800.
  - A partial void of 1 unit → the voided copy carries 1.600.
  - Cancel a paid takeaway with a promo → refund = payment total; line discounts are unchanged.
  - Guest QR order with a promo: `my_orders` total == POS `card.total` == Σ line amounts the payment uses.
- Commit `feat(payments): keep order-time promo discounts at payment`.

### Task 3: Discounts tab on the Menu page (reviewed)
**Files:**
- `app/Http/Controllers/MenuDiscountController.php` (store/update/destroy).
- `routes/web.php`: inside the `can:master.menu` group :148, `POST menu-discounts`, `PUT menu-discounts/{menuDiscount}`, `DELETE menu-discounts/{menuDiscount}`.
- `MenuItemController::index` :31-50: prop `discounts`.
- `resources/js/pages/menu/index.tsx` :83-92: third view.
- New `components/menu/discount-list.tsx` and `components/menu/discount-form.tsx`.
- New `components/menu/schedule-fields.tsx`, extracted from `bundle-form.tsx` :183-218 (days, hours, first/last day). The markup must stay byte-identical so `menu-edit-bundle` stays green.
- Export `when`/`status` from `bundle-list.tsx`, typed structurally (the schedule fields + `is_active`).
- `tests/Browser/Fidelity/MenuFidelityTest.php` (`menuList` hides `role=tab[name=/Discounts/]`, reason in a comment).
- Tests: `tests/Feature/MenuDiscountTest.php`, `tests/Browser/MenuDiscountsTest.php`.

- Rules:
  - `name` required ≤60.
  - `type` in percent|amount.
  - `value` integer ≥1. When percent, ≤100 → "A discount cannot be more than 100%". When amount, ≤ `ShiftService::MAX_CASH`.
  - `menu_item_ids` array min 1 ("Pick at least one item"), each exists and not archived.
  - Schedule rules copied from `BundleController` :76-80 plus `starts_on`/`ends_on`.
  - `is_active` bool.
- Audit `menu_discount.saved` / `menu_discount.deleted` / `menu_discount.toggled`, as `BundleController`. A referenced discount → switched off, flash "This discount is on past orders, so it was switched off instead."
- `discounts` prop is `null` without `master.menu`; otherwise a list of `{id, name, type, value, days, starts_at, ends_at, starts_on, ends_on, is_active, menu_item_ids, item_names}`.
- Tabs: `Items {n}`, `Bundles {n}`, `Discounts {n}`, shown when ≥2 views exist. `?view=discounts` opens it. Header button **Add discount** on this view. Subtitle: "{n} discounts · applied automatically when an item is ordered".
- List:
  - Columns **Discount** (name) · **Value** (`−20%` / `−Rp 5.000`) · **Items** (count + first two names) · **Available** (`when()`) · **Status** (`status()`, no sold out) · edit (`aria-label="Edit {name}"`).
  - Search "Search discounts…".
  - Empty: "No discounts yet. Add one to run a promo on chosen items."
- Sheet (`PosSheet` 520, title "Add discount" / "Edit discount"):
  - **Name**.
  - **Value** with `SegmentedToggle` `Rp | %` (`aria-label="Discount type"`).
  - **Items**: a category `Select` ("All categories"), search "Search items…", checkbox rows (archived and bundles excluded), caption "{n} items selected".
  - `ScheduleFields`.
  - Switch **Active**.
  - Footer **Save**; **Delete discount** when editing.
- Wrap the list and the sheet body in `pos-touch`.
- Tests:
  - Feature: CRUD; 403 for Kasir/Dapur; percent 150 → 422 with the message; no items → 422; delete unreferenced → gone; delete referenced → `is_active` false.
  - Browser at 1440: add "Happy hour" 20% on Iced Tea, Mon–Fri 14:00–17:00 → the row reads "−20%" and "Mon–Fri 14:00–17:00".
  - Browser at 744×1133: the tab and **Add discount** are tappable and the sheet controls are ≥40px tall.
  - All `MenuFidelityTest` keys green.
- Commit `feat(menu): discounts tab to schedule promos`.

### Task 4: Promo on POS and guest QR menu cards and carts (reviewed)
**Files:**
- `app/Http/Controllers/PosController.php` `index` :41-46, and `Guest/GuestOrderController.php` `menu` :50-60: each item + `promos` (from `MenuDiscounts::forMenu()`, `[]` if none).
- `resources/js/lib/money.ts`: `promoFor`.
- `components/item-sheet.tsx`: item type + `promoOff`.
- `components/pos/menu-grid.tsx` :70-80.
- `pages/guest/menu.tsx` :98, cart :42/137/147.
- `components/pos/order-summary.tsx`: quote :53, cart lines :233-239, already-ordered rows.
- `components/pos/split-dialog.tsx` `quoteOf` :58.
- Tests: `tests/Browser/MenuPromoTest.php`.

**Interfaces — Produces (TS):**
- `promoFor(promos: Promo[], unit: number, qty: number): { promo: Promo; amount: number } | null` — same rule as `MenuDiscounts::apply` (largest amount, tie → lowest id).
- `promoOff(l: CartLine): number` — 0 for bundles.

- Card, only when `promoFor(i.promos, i.price, 1)`:
  - the price row shows `<s>` normal price (muted, caption) + the promo price;
  - a small label with the promo name (`Badge` variant info, truncate).
  - The compact card keeps one line: promo price + label only.
  - Same on the guest card. Bundle cards are untouched.
- Cart line: price = `unit×qty − promoOff`, with the normal amount struck through under it. Quote inputs use `promoOff` for cart lines and `discount_amount` for ordered lines. Already-ordered rows show `qty×unit_price − discount_amount`.
- Split dialog: per line, discount for `n` units = `Math.floor(d*n/qty)` (`qty`, `d` as stored), mirroring `splitLine`.
- The cart is a preview only: the server prices again at order time. A promo that ends while the page is open shows its server price after sending.
- Tests:
  - With an active 20% promo on Iced Tea, the POS card shows "Rp 12.000" struck, "Rp 9.600" and "Happy hour". The cart line total is Rp 9.600. After **Send**, the bill's Already ordered row shows Rp 9.600.
  - The same on the guest menu, and "My orders" shows Rp 9.600.
  - No promo → no `<s>` on any card.
  - POS and Menu fidelity green.
- Commit `feat(pos): show promo prices on menu cards and carts`.

### Task 5: Payment dialog — promo prefill and a converting Rp/% toggle (reviewed)
**Files:** `resources/js/components/pos/payment-dialog.tsx` (state :28-52, header toggle :116-117, `Cell` :213-230, recap column), `tests/Browser/DiscountToggleTest.php` (`one toggle … clears them all` :39 is rewritten to the new rule), `tests/Browser/MenuPromoTest.php`.

- Each field's state is `{ type: 'amount' | 'percent'; value: number } | null`, keyed by line id (plus one for the bill).
  - It starts from the line's stored promo: `discount_type`/`discount_value` when the line's `promo` is set, otherwise null.
  - The toggle (`mode`) changes **only the display**:
    - a value of the other type shows converted: Rp→% = `amount/lineAmount×100` with ≤2 decimals, trailing zeros trimmed;
    - %→Rp = `lineDiscount(lineAmount, value)`;
    - the bill field converts against the subtotal after item discounts.
  - Typing sets `{type: mode, value}`. Focus selects all, so the first key replaces a converted value.
  - Manual % stays 1–100 ("Max 100%").
- Payload: `line_discounts` = one entry for **every** line, `{line_id, type: f?.type ?? null, value: f?.value ?? 0}`. Untouched promo fields therefore send their original type/value (Task 2 keeps the stored rupiah).
- Promo rows: a caption under the item name: `Promo · {name}`.
- Without `pos.discount` (recap view): a row **Promo discounts** −Rp {Σ} above Tax, only when > 0. No inputs (locked). Totals use the stored amounts.
- Remove "switching clears all fields". `HINT` copy is unchanged.
- Tests:
  - Rp 3.000 promo on 14.000: the field reads 3.000. Toggle % → "21.43". Toggle Rp → "3.000". Pay → stored `amount`/3.000/3.000 and `menu_discount_id` kept.
  - Manual 10 in % on 50.000 → toggle Rp shows 5.000. Pay records `percent`/10.
  - Clear a promo field → paid line has discount 0, `menu_discount_id` null.
  - A Kasir without `pos.discount` sees "Promo discounts −Rp 4.800" and pays the promo total.
  - `pos-payment-with-discount` fidelity green with no mask change.
- Commit `feat(pos): prefill promo discounts; Rp/% toggle converts`.

### Task 6: Sales report — promo vs other discounts (reviewed)
**Files:** `app/Services/SalesFigures.php` (`figures` :21-31), `app/Http/Controllers/SalesReportController.php` (`index` breakdown :79, new `promos()`, `export` summary :94 + section), `resources/js/pages/reports/sales.tsx` (breakdown :403-412, a card after bundles :419), `tests/Feature/SalesReportTest.php`.

- `figures()` + `promo_discounts`: in the same `ld` subquery, `sum(discount_amount) filter (where menu_discount_id is not null)`. It covers the same payments in the window as `discounts`, so promo ≤ discounts always.
- `promos(array $w)`: lines of paid orders (`soldLines`) joined to `menu_discounts`, grouped by id → `{name, qty, discount}`, ordered by discount desc.
- Breakdown:
  - when `promo_discounts > 0`, the **Discounts** row becomes two rows: **Promo discounts** and **Other discounts** (= discounts − promo);
  - when 0, the current single **Discounts** row (fidelity seed).
- Card **Promos** (only when the list is non-empty; same `Card`/`Ranking` look as Bundles): columns Promo · Items · Discount.
- CSV: the summary gets `Promo discounts`, plus a `Promos` section (`Promo`, `Items`, `Discount (Rp)`).
- Tests:
  - A promo line plus a manual line plus a bill discount → promo = the promo line only; other = the rest; sum = `discounts`.
  - A split promo line paid by two guests counts its discount once.
  - A refunded takeaway with a promo → the promo stays in its window's discounts and the refund is in refunds (same as today's discounts).
  - The CSV has the row and the section.
  - Sales fidelity green.
- Commit `feat(reports): promo discounts in the sales report`.
