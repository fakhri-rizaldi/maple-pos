# Maple POS Phase 1 ("the cafe can sell") Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. **Every implementer also uses the `ponytail:ponytail` skill (level full) while writing code.**

**Goal:** A Laravel + Inertia React POS where staff sign in with a PIN, guests order from a table QR, the cashier accepts and takes cash (split by item, discounts), the kitchen cooks from a realtime display, and ingredient stock is deducted by recipe.

**Architecture:** One Laravel app from the official React starter kit. Business rules live in a few plain service classes (`app/Services`) called by thin controllers; money math is one pure class. Inertia pages under `resources/js/pages`, Maple tokens ported into the starter kit's shadcn theme. Realtime with Reverb + Echo for staff screens; the guest page polls.

**Tech Stack:** PHP 8.4, Laravel (latest, React starter kit), Inertia, React + TypeScript, Tailwind v4, shadcn/ui, PostgreSQL, spatie/laravel-permission, Laravel Reverb + laravel-echo, Pest (+ pestphp/pest-plugin-browser for E2E), Docker for Dokploy.

**Spec:** `docs/superpowers/specs/2026-12-12-maple-pos-phase1-design.md` (read it before any task).

**Design references:** `docs/design/*.png` (one PNG per FigCraft screen, file name = page number + screen). The exact layout recipe of every screen is in `~/Project/maple-design-system-work/figcraft/build_figcraft.py` (function names given per task). Visual components and tokens: `~/Project/maple-design-system/packages/brand/src/theme.css`, `packages/ui/src/components/*.tsx`, `packages/components/src/{atoms,molecules,organisms}`. Copy what a task needs; never add the UI kit as a dependency.

## Global Constraints

- English for all UI text, code, comments and commit messages. No AI attribution lines in commits.
- Money is integer rupiah (`int`); quantities in base units are `decimal(14,3)`; average cost per base unit is `decimal(14,4)`.
- Totals, prices, option deltas and discounts are computed on the server from the database; request values for them are ignored.
- Every staff route is authorised on the server by permission key (spatie); hiding UI is not protection.
- Money/stock actions run in `DB::transaction` with `lockForUpdate` on the rows they change.
- Idempotency: order creation (cashier and guest), payment, goods-receipt post and shift open take an `idempotency_key` (uuid from the frontend, unique column); a repeat returns the first result.
- Discount: percent ≤ 100 or amount ≤ the line/bill amount; nothing below Rp 0; validated in FormRequest AND mirrored in the input.
- Tax 10% on the discounted amount, prices exclude tax, rounding to the nearest Rp 100, service charge 0 (all from settings).
- Business day changes at 04:00 Asia/Jakarta (setting `business_day_start`).
- Stock is deducted when an order becomes Pending; void while Pending returns stock (`return_void`); void at Cooking or later keeps it (`waste_void`) and needs a PIN from a user with `pos.approve_void`.
- Staff screens target tablet 768–1279 and desktop ≥ 1280 (sidebar Collapsed / Expanded); below 768 the sidebar is a sheet and tables scroll; guest pages are phone-first (390).
- Tests: Pest feature tests for every money, stock and permission rule; browser tests in Task 18.

## Permission keys (seed exactly these 35)

| Group | Keys (label) | Kasir | Dapur |
|---|---|---|---|
| POS | `pos.order` (Create orders and take payment), `pos.accept_qr`, `pos.mark_served`, `pos.void_before_kitchen`, `pos.discount`, `pos.approve_void`, `pos.approve_refund`, `pos.shift` | all except approve_void, approve_refund | – |
| Kitchen | `kitchen.view`, `kitchen.update` | – | both |
| Reports | `reports.orders`, `reports.sales`, `reports.insights`, `reports.insights_refresh`, `reports.export` | reports.orders | – |
| Staff | `staff.attendance`, `staff.shifts` | – | – |
| Stock | `stock.receive`, `stock.waste`, `stock.opname`, `stock.opname_approve`, `stock.history` | – | receive, waste, opname, history |
| Master Data | `master.menu`, `master.bundles`, `master.ingredients`, `master.suppliers`, `master.customers`, `master.tables`, `master.parameters`, `master.users` | – | – |
| Settings | `settings.access`, `settings.outlet`, `settings.banner`, `settings.printer`, `settings.notifications` | settings.printer | – |

Owner role has every permission and cannot be edited. Labels and descriptions: `22-user-access-roles-and-permissions.png`.

## Decisions this plan adds (spec was silent)

- **Bill discount with split bill:** the "whole bill" discount field in Payment applies to the lines being paid in that payment (with no split, that is the whole bill).
- **Guest status updates:** the guest status page polls every 10 s (no websocket for guests).
- **Kitchen tablet / TV:** the kitchen signs in with a Dapur user; the TV opens `/queue?token=…` with a `queue_display_token` setting (read-only, pickup numbers only).
- **Option recipe adjustments** are stored in base units and may be negative (e.g. "No cheese" −1 slice); a line's deduction never goes below 0 per ingredient.

## Review Focus

1. Double submit or network retry on Send order / Pay / Post receipt / Open shift → exactly one record (tests in Tasks 6, 10, 14, 15).
2. Two cashiers accepting orders for the last portion at once → both accepted, stock may go negative, item shows sold out, no exception (Task 10).
3. Guest posting another table's bill id, an option id from another item, a price or qty ≤ 0 → 404/422, nothing stored (Task 11).
4. Pickup number around 03:59 → 04:00 → T-001 restarts only at 04:00 (Task 4).
5. 100% discount on every line and the bill → total Rp 0, tax 0, never negative; amount discount larger than the line → 422 (Task 15).

## File structure (created over the tasks)

```
app/Models/            User, Setting, Unit, Supplier, Ingredient, PurchaseUnit, StockMovement, GoodsReceipt, GoodsReceiptLine,
                       MenuCategory, MenuItem, RecipeLine, OptionGroup, OptionChoice, OptionRecipeLine, Table, Bill, Order,
                       OrderLine, Payment, PaymentMethod, Shift, AuditLog, Sequence
app/Services/          BusinessDay, Numbers, StockLedger, Availability, OrderService, BillMath, PaymentService, ShiftService, Audit
app/Events/            OrderUpdated (broadcast)
app/Http/Controllers/  Auth/PinLoginController, UserController, AccessController, SettingController, IngredientController,
                       SupplierController, GoodsReceiptController, StockHistoryController, MenuItemController, TableController,
                       Guest/GuestOrderController, PosController, OrderController, KitchenController, QueueController,
                       PaymentController, ShiftController, ReceiptController, DashboardController
resources/js/pages/    auth/login, dashboard, pos/index, kitchen/index, queue/index, guest/menu, guest/status,
                       menu/index, ingredients/index, suppliers/index, goods-receipts/index, goods-receipts/form,
                       stock-history/index, tables/index, tables/print, users/index, access/index, settings/index, receipts/show
resources/js/components/maple/   ported Maple pieces (status badge, money, stat card, kitchen ticket, order line, pin input, page header)
database/seeders/      PermissionSeeder, DemoSeeder (design sample data)
docker/                Dockerfile, nginx.conf, compose.dokploy.yml
tests/Feature/...  tests/Unit/...  tests/Browser/...
```

---

## Milestone 0 · Foundation

### Task 1: Scaffold, theme, test tooling

**Files:**
- Create: the app (`laravel new` output), `compose.yaml` (Postgres 17 on port 5434 for dev), `resources/css/app.css` (theme), `tests/Browser/SmokeTest.php`
- Modify: `.env.example`, `README.md`

**Interfaces:**
- Produces: running app on Herd at `http://maple-pos.test`, Postgres DB `maple_pos`, `npm run dev`, `php artisan test` running Unit + Feature + Browser suites.

- [ ] **Step 1:** In `~/Project/maple-pos` (already a git repo with `docs/`), create the app with the official React starter kit and Pest into the existing folder (create in a temp dir and move files in if the installer refuses a non-empty dir). Keep `docs/`.
- [ ] **Step 2:** Remove starter features the spec does not use: registration, password reset, email verification, two-factor, profile/password/appearance settings pages and their tests and routes. Keep the app shell (sidebar layout, shadcn `components/ui`).
- [ ] **Step 3:** Add `compose.yaml` with `postgres:17` (db `maple_pos`, user/pass `maple`, port `5434:5432`), set `.env`/`.env.example` to pgsql on `127.0.0.1:5434`, `APP_TIMEZONE=Asia/Jakarta`, `APP_LOCALE=en`. `docker compose up -d && php artisan migrate` succeeds.
- [ ] **Step 4:** Port the theme: copy the CSS variables (light + dark), radius scale, shadows and Poppins from `packages/brand/src/theme.css` into `resources/css/app.css`, mapped onto the starter kit's shadcn variable names (`--primary`, `--background`, `--card`, …); add Poppins (Regular/Medium/SemiBold/Bold) from `~/Project/maple-design-system-work/fonts`. Copy `logo-full.png` and `logo-mark.png` from `~/Project/maple-design-system-work/assets` to `public/images`.
- [ ] **Step 5:** `composer require pestphp/pest-plugin-browser --dev`, `npm i -D playwright`, `npx playwright install chromium`.
- [ ] **Step 6:** Write `tests/Browser/SmokeTest.php`: `it('shows the login page')` visits `/` and `assertSee('Welcome back')` (the login page comes in Task 2; until then assert the starter's login text and update in Task 2).
- [ ] **Step 7:** Run `php artisan test` → all green; `npm run build` → no TypeScript errors.
- [ ] **Step 8:** Commit `chore: scaffold Laravel React app with Maple theme and test tooling`.

### Task 1b: Maple base components and dev kit page

Port the generic Maple components once, so every later task composes them instead of re-making them. Domain pieces (sidebar, kitchen ticket, product card, order line) stay in their own tasks.

Design: `docs/design/components/<name>.png` (one PNG per FigCraft component set, every variant shown) and `docs/design/*` screens for context. Source to copy from: `~/Project/maple-design-system/packages/ui/src/components/*.tsx` (shadcn base) and `packages/components/src/{atoms,molecules}/*App.tsx` (Maple variants); exact sizes, radii and tones per variant are in `build_figcraft.py` renderers `r_button`, `r_icon_button`, `r_badge`, `r_avatar`, `r_checkbox`, `r_radio`, `r_switch`, `r_input`, `r_textarea`, `r_select`, `r_search`, `r_pin`, `r_stepper`, `r_upload`, `r_tab`, `r_page_item`, `r_table_row`, `r_stat`, `r_card`, `r_page_header`, `r_empty`, `r_toast`, `r_dialog`, `r_logo`.

**Files:**
- Create/replace in `resources/js/components/ui/`: button (variants Primary, Secondary, Outline, Ghost, Destructive, Link; sizes SM/MD/LG; loading state), badge (tones Neutral, Primary, Success, Warning, Danger, Info × Soft/Solid/Outline), avatar (initials/image, XS–XL), checkbox, radio-group, switch, input (label, helper, error), textarea, select, tabs (Segmented and Underline styles), pagination, table, dialog, sheet (side panel 480–600 px), sonner toast themed with Maple tokens
- Create in `resources/js/components/maple/`: `icon-button.tsx`, `search-bar.tsx`, `pin-input.tsx` (6 boxes, error state; Task 2 consumes it), `quantity-stepper.tsx`, `image-upload.tsx` (empty/filled/dragging/error), `stat-card.tsx`, `page-header.tsx`, `empty-state.tsx`, `logo.tsx` (Full/Mark, Transparent/Tile), `money.tsx` + `resources/js/lib/money.ts` (`formatRupiah(n: number): string` → 'Rp 162.800'; `parseDiscount(input: string): {type:'percent'|'amount', value:number} | null` → '10%' → percent 10, '7.000' → amount 7000)
- Create: `resources/js/pages/dev/kit.tsx` + route `GET /dev/kit` registered only when `app()->isLocal()`
- Test: `resources/js/lib/money.test.ts` is NOT added (no JS test runner); instead `tests/Browser/KitTest.php`

**Interfaces:**
- Produces: the components above with props named after the design's variant axes (e.g. `<Button variant="outline" size="sm" loading>`, `<Badge tone="warning" appearance="soft">`, `<PinInput length={6} value onChange error />`, `<StatCard label value helper tone />`, `<PageHeader title subtitle actions />`), `formatRupiah`, `parseDiscount`.

- [ ] **Step 1: Write the failing browser test** `tests/Browser/KitTest.php`:
```php
it('renders every base component on the dev kit page')   // visit('/dev/kit') → assertSee 'Button', 'Badge', 'PIN input', 'Stat card', 'Rp 162.800'; assertNoJavascriptErrors()
it('formats rupiah and parses discounts in the browser')  // the kit page shows formatRupiah(162800) = 'Rp 162.800', parseDiscount('10%') = percent 10, parseDiscount('7.000') = amount 7000, parseDiscount('abc') = invalid
it('is not available outside local')                     // app env production → GET /dev/kit 404 (feature test)
```
- [ ] **Step 2:** Run `php artisan test --filter=KitTest` → FAIL.
- [ ] **Step 3:** Implement the components and the kit page (one section per component, every variant from its PNG, light and dark).
- [ ] **Step 4:** Run → PASS. Take screenshots of `/dev/kit` at 1440 and 1024 (`->screenshot()`), compare by eye with `docs/design/components/*.png` and fix visible differences (colour, radius, size, weight).
- [ ] **Step 5:** `npm run build` clean. Commit `feat: Maple base components and dev kit page`.

### Task 2: Username + PIN login, lockout, audit log

Design: `10-login-desktop-default.png`, `10-login-desktop-error.png`, `10-login-tablet-default.png` (logo option A, transparent); recipe `login_form()` in build_figcraft.py.

**Files:**
- Create: migration altering `users` (add `username` unique, `pin` string, `is_active` bool default true, `failed_pin_attempts` smallint default 0, `locked_at` timestamp nullable; drop `email`, `email_verified_at`, `password`), migration `audit_logs` (id, user_id nullable, action string, subject_type/subject_id nullable morph, data jsonb, created_at), `app/Services/Audit.php`, `app/Models/AuditLog.php`, `app/Http/Controllers/Auth/PinLoginController.php`, `resources/js/pages/auth/login.tsx` (uses `PinInput` from Task 1b)
- Test: `tests/Feature/Auth/PinLoginTest.php`

**Interfaces:**
- Produces: `Audit::log(string $action, ?Model $subject = null, array $data = []): void`; `User` casts `pin` as `hashed`; `User::verifyPin(string $pin): bool`; routes `GET /login`, `POST /login`, `POST /logout`.

- [ ] **Step 1: Write the failing tests**
```php
it('signs in with username and 6-digit PIN')          // POST /login {username:'tazrin', pin:'123456'} → redirect /dashboard, authenticated
it('rejects a wrong PIN and counts attempts')         // failed_pin_attempts === 1, error on 'pin': 'Incorrect PIN'
it('locks the account after 5 wrong PINs')            // 5 wrong → locked_at not null; 6th with the right PIN → error 'Account locked. Ask the Owner to reset your PIN.'
it('resets the counter after a successful sign in')   // 2 wrong + 1 right → failed_pin_attempts === 0
it('refuses inactive users')                          // is_active false → error, not authenticated
it('rate limits by ip')                                // 10 attempts/minute per IP → 429
it('requires exactly 6 digits')                        // pin '12345' and 'abcdef' → 422
```
- [ ] **Step 2:** Run `php artisan test --filter=PinLoginTest` → FAIL.
- [ ] **Step 3:** Implement migration, `PinLoginController` (`Auth::login` after `verifyPin`; lock at 5; `Audit::log('auth.locked', $user)` when locking), route rate limiter `login` (10/min per IP), and `login.tsx` per the design (username input + 6-box PIN input, error alert, logo option A). Update `UserFactory` (username, pin '123456').
- [ ] **Step 4:** Run the tests → PASS; update `SmokeTest` to `assertSee('Welcome back')` → PASS.
- [ ] **Step 5:** Commit `feat: username and PIN sign in with lockout`.

### Task 3: Roles, permissions, Users and User Access pages, app shell

Design: `22-user-access-roles-and-permissions.png`, `22-user-access-add-role.png`, `23-users-all-users.png`, `23-users-edit-user.png`, `23-users-reset-pin.png`, sidebar in any staff screen (e.g. `12-dashboard-shift-active.png`); recipes `rbac_page()`, `users_list()`, `user_form()`, `reset_pin()`, `r_sidebar()` + `NAV_TREE`.

**Files:**
- Create: `database/seeders/PermissionSeeder.php`, `app/Http/Controllers/UserController.php`, `app/Http/Controllers/AccessController.php`, `resources/js/pages/users/index.tsx`, `resources/js/pages/access/index.tsx`, `resources/js/components/app-sidebar.tsx` (replace starter content)
- Modify: `app/Http/Middleware/HandleInertiaRequests.php` (share `auth.user` with `permissions: string[]` and `roles`), `routes/web.php`
- Test: `tests/Feature/AccessTest.php`, `tests/Feature/UserTest.php`

**Interfaces:**
- Produces: roles `Owner`, `Kasir`, `Dapur`; middleware usage `->middleware('can:<key>')` on every staff route from now on; shared prop `auth.user.permissions`; sidebar shows only items the user can open (Phase 1 items: Dashboard, POS › POS Menu / Menu List / Order TV Display / Kitchen Display, Master Data › Master Ingredients / Suppliers / Users / Tables / User Access / Stock › Goods Receipt / Stock History, Settings; items of later phases are not rendered).

- [ ] **Step 1: Write the failing tests**
```php
it('seeds exactly 35 permissions and the three roles')            // Permission::count() === 35; Kasir has 8 keys from the table; Dapur 6
it('owner role always has every permission and cannot be edited')  // PUT /access {role:'Owner', ...} → 403 or ignored; Owner still has 35
it('owner ticks a permission for Kasir')                           // PUT /access → Kasir->hasPermissionTo('pos.approve_void'); audit 'access.changed'
it('creates a role copied from another')                           // POST /access/roles {name:'Shift lead', copy_from:'Kasir'} → same 8 keys
it('blocks Kasir and Dapur from users and access pages')           // GET /users, /access as Kasir → 403
it('creates a user with a role and PIN')                           // POST /users → user exists, pin hashed, role Kasir
it('resets a PIN, unlocks and logs it')                            // POST /users/{u}/reset-pin {pin:'654321'} → locked_at null, failed 0, audit 'user.pin_reset'
it('deactivates instead of deleting')                              // DELETE /users/{u} → is_active false, row still there
```
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement seeder (labels/descriptions stored in a `PERMISSIONS` const array on the seeder, exported to the page), controllers, pages per design (matrix with Owner column disabled; users table + side panel; Reset PIN dialog), sidebar (Expanded ≥ 1280, Collapsed icons 768–1279, Sheet < 768).
- [ ] **Step 4:** Run → PASS. Commit `feat: roles, permissions, users and user access`.

---

## Milestone 1 · Catalog and stock

### Task 4: Settings, business day, number sequences

Design: `31-settings-general.png`, `31-settings-printer-receipt.png` (only the fields below); recipe `settings_general()`, `settings_printer()`.

**Files:**
- Create: migrations `settings` (key string primary, value jsonb), `sequences` (key string, business_date date, value int, primary(key, business_date)); `app/Models/Setting.php`, `app/Services/BusinessDay.php`, `app/Services/Numbers.php`, `app/Http/Controllers/SettingController.php`, `resources/js/pages/settings/index.tsx`
- Test: `tests/Unit/BusinessDayTest.php`, `tests/Feature/NumbersTest.php`, `tests/Feature/SettingTest.php`

**Interfaces:**
- Produces: `Setting::get(string $key, mixed $default = null): mixed`, `Setting::put(string $key, mixed $value): void` (cached); keys and defaults: `outlet_name` 'The Maple Board Game Cafe', `outlet_address`, `outlet_phone`, `outlet_instagram`, `logo_path`, `tax_rate` 10, `rounding` 100, `service_rate` 0, `business_day_start` '04:00', `paper_width` 80, `kitchen_late_minutes` 12, `queue_display_token` (random, regenerable), `receipt_footer` 'Thank you for playing with us! · See you next game.'
- `BusinessDay::date(?CarbonInterface $at = null): CarbonImmutable` (date in Asia/Jakarta, minus one day before `business_day_start`)
- `Numbers::next(string $key): int` (per business day, `lockForUpdate` on the sequence row); `Numbers::pickup(): string` → 'T-001'; `Numbers::order(): string` → '#MK' + global counter (key `order`, business_date fixed '2000-01-01') starting at 10001.

- [ ] **Step 1: Write the failing tests**
```php
// BusinessDayTest
it('counts 03:59 as the previous business day')   // 2026-12-13 03:59 WIB → 2026-12-12
it('starts a new day at 04:00')                    // 2026-12-13 04:00 WIB → 2026-12-13
// NumbersTest
it('numbers pickups T-001, T-002 within a business day and restarts at 04:00')
it('never repeats an order number')               // 50 calls → 50 unique '#MK10001'..'#MK10050'
// SettingTest
it('lets only settings.outlet / settings.printer holders save their fields') // Kasir can PUT paper_width (settings.printer) but not tax_rate → 403
it('validates tax 0–100, rounding in [1,100,500,1000], paper width in [58,80]')
```
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. Settings page: General (name, address, phone, Instagram, logo upload: png/jpg/svg ≤ 2 MB), Tax & rounding, Printer (paper width), Kitchen (late minutes), Queue display (regenerate token).
- [ ] **Step 4:** Run → PASS. Commit `feat: settings, business day and number sequences`.

### Task 5: Units, ingredients, suppliers

Design: `21-master-ingredients-all-ingredients.png`, `21-master-ingredients-edit-ingredient.png`, `29-suppliers-all-suppliers.png`, `29-suppliers-supplier-detail.png` (Phase 1: name, contact, WhatsApp, payment text, lead time, delivery days, note; no "last prices" table yet); recipes `ingredients_list()`, `ingredient_form()`, `suppliers_list()`, `supplier_form()`.

**Files:**
- Create: migrations `units` (name, symbol unique, type enum weight|volume|count, factor decimal(14,6) to base, is_base bool, is_active), `suppliers` (name, contact_name, phone, payment_terms string, lead_time_days smallint default 1, delivery_days jsonb, note, is_active), `ingredients` (name, category string, base_unit_id, stock_qty decimal(14,3) default 0, avg_cost decimal(14,4) default 0, yield_pct smallint default 100, min_stock decimal(14,3) default 0, supplier_id nullable, lead_time_days nullable, is_active), `purchase_units` (ingredient_id, name, contains_qty decimal(14,3), last_price int nullable); models; `UnitSeeder` (g base weight, kg 1000 g, ml base volume, L 1000 ml, pcs base count); controllers + pages.
- Test: `tests/Feature/IngredientTest.php`, `tests/Feature/SupplierTest.php`, `tests/Unit/UnitTest.php`

**Interfaces:**
- Produces: `Unit::toBase(float $qty): float` (qty × factor); `Unit::sameTypeAs(Unit $other): bool`; `Ingredient::recipeCostPerBase(): float` = avg_cost ÷ (yield_pct / 100); `Ingredient::lowStock(): bool` (stock_qty < min_stock); `Ingredient::effectiveLeadTime(): int` (own or supplier's).

- [ ] **Step 1: Write the failing tests**
```php
it('converts 2 kg to 2000 g')
it('refuses a unit of another type for an ingredient line')          // ingredient base g, purchase unit in ml → 422 'Unit must be a weight unit'
it('costs lettuce in recipes at average ÷ yield')                    // avg 16, yield 80 → 20.0
it('lead time follows the main supplier unless set on the ingredient') // supplier 2, own null → 2; own 1 → 1
it('blocks ingredient pages without master.ingredients')              // Kasir → 403
it('never accepts stock_qty or avg_cost from the form')               // POST with stock_qty 999 → saved 0
```
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement CRUD (deactivate, never delete when referenced), pages per design (stock shown read-only with link text "Changed by goods receipts and sales").
- [ ] **Step 4:** Run → PASS. Commit `feat: units, ingredients and suppliers`.

### Task 6: Stock ledger, goods receipt, stock history

Design: `28-goods-receipt-all-receipts.png` (without "Suggested to buy"), `28-goods-receipt-new-receipt.png`, `27-stock-history-all-movements.png`; recipes `gr_list()`, `gr_form()`, `stock_history()`.

**Files:**
- Create: migrations `stock_movements` (ingredient_id, type enum goods_receipt|sale|return_void|waste_void|adjustment, qty_change decimal(14,3), balance_after decimal(14,3), unit_cost decimal(14,4), reference_type/reference_id nullable, user_id nullable, note nullable, created_at), `goods_receipts` (number unique 'GR-0001', supplier_id, received_on date, supplier_note_no nullable, status enum draft|posted, total int, idempotency_key uuid unique nullable, posted_at, user_id), `goods_receipt_lines` (goods_receipt_id, ingredient_id, purchase_unit_id, qty decimal(10,3), price int, line_total int, base_qty decimal(14,3)); `app/Services/StockLedger.php`; controllers + pages.
- Test: `tests/Feature/StockLedgerTest.php`, `tests/Feature/GoodsReceiptTest.php`

**Interfaces:**
- Produces: `StockLedger::move(Ingredient $ingredient, float $qtyChange, string $type, ?Model $reference = null, ?string $note = null): StockMovement` — caller holds the transaction; method locks the ingredient row, updates `stock_qty`, writes `balance_after` and `unit_cost` (current avg_cost). This is the ONLY place that changes `stock_qty`.
- `StockLedger::receive(GoodsReceipt $gr): void` — for each line: new avg = (stock_qty × avg_cost + line_total) ÷ (stock_qty + base_qty) (if stock_qty ≤ 0 use line price per base), then `move(+base_qty, 'goods_receipt')`, update `purchase_units.last_price`; marks posted.

- [ ] **Step 1: Write the failing tests**
```php
it('moves stock only through the ledger with a running balance')       // +3000 then −150 → balances 3000, 2850
it('recalculates weighted average cost on receipt')                     // stock 2050 g @130, receive 3 kg @ Rp145.000 → avg 138.9109 (round 4), stock 5050
it('uses the purchase price when stock was zero or negative')           // stock −20 @0, receive 1 kg @16.000 → avg 16.0
it('posts a receipt once even when submitted twice with the same key')  // 2× POST /goods-receipts/{gr}/post key K → 1 movement per line
it('does not edit a posted receipt')                                    // PUT posted → 422 'Posted receipts cannot be changed'
it('flags a price above the last purchase')                             // last 129.500, new 145.000 → line.price_change_pct 12 in the page props
it('lists stock history read-only with type, reference, change, balance') // GET /stock-history as Dapur 200, as Kasir 403
```
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. Receipt form: lines in purchase units, "Adds" shows base qty, "Average cost after" preview computed server-side in an Inertia partial reload; Post button disabled while submitting, sends `idempotency_key`.
- [ ] **Step 4:** Run → PASS. Commit `feat: stock ledger, goods receipt and stock history`.

### Task 7: Menu, recipes, option groups

Design: `14-menu-list-all-items.png`, `14-menu-list-add-item.png`, `14-menu-list-edit-item-details.png`, `14-menu-list-edit-item-recipe.png`; add a third tab **Options** in the same side panel (not designed: group name, required/optional, min/max choices, choices with price delta and recipe adjustments, same row style as Recipe); recipes `menu_list()`, `item_form()`, `recipe_form()`.

**Files:**
- Create: migrations `menu_categories` (name, sort, is_active), `menu_items` (menu_category_id, name, description, price int, photo_path, is_available bool default true, show_in_qr bool default true, allow_notes bool default true, sort), `recipe_lines` (menu_item_id, ingredient_id, qty decimal(10,3), unit_id, base_qty decimal(14,3)), `option_groups` (menu_item_id, name, min_select smallint, max_select smallint, sort), `option_choices` (option_group_id, name, price_delta int default 0, sort, is_active), `option_recipe_lines` (option_choice_id, ingredient_id, base_qty decimal(14,3) — may be negative); models; `MenuItemController`; `resources/js/pages/menu/index.tsx` (+ panel components).
- Test: `tests/Feature/MenuTest.php`

**Interfaces:**
- Produces: `MenuItem::portionCost(): int` (Σ base_qty × ingredient recipeCostPerBase, rounded); `MenuItem::ingredientNeeds(array $choiceIds = []): array<int ingredient_id, float base_qty>` (recipe + chosen options' adjustments, each ingredient floored at 0); `OptionGroup::isRequired(): bool` (min_select ≥ 1).

- [ ] **Step 1: Write the failing tests**
```php
it('computes portion cost and margin from recipes')           // Cheese Burger recipe from build_figcraft.py RECIPE → cost 13.600, margin 61% at Rp 35.000
it('adds option adjustments to ingredient needs')             // Extra cheese +1 cheddar → cheddar need 2; 'No cheese' −1 → 0 (never negative)
it('validates option groups')                                 // min 1 > max 0 → 422; max_select < 1 → 422
it('stores recipe qty in base units')                         // 0.015 kg lettuce → base_qty 15
it('uploads a photo up to 2 MB, jpg/png/webp only')
it('blocks menu pages without master.menu')
```
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement; seed categories Food/Drinks/Snacks/Dessert and the 8 sample menu items, photos from `~/Project/maple-design-system-work/assets/food-*-clean.png` / `cat-*.png`, Cheese Burger recipe from `RECIPE` in build_figcraft.py, one option group on Iced Orange (Temperature: Iced / Hot required) and Cheese Burger (Extras: Extra cheese +5.000 +1 cheddar, optional) in `DemoSeeder`.
- [ ] **Step 4:** Run → PASS. Commit `feat: menu items, recipes and option groups`.

### Task 8: Availability (sold out)

**Files:**
- Create: `app/Services/Availability.php`
- Test: `tests/Feature/AvailabilityTest.php`

**Interfaces:**
- Produces: `Availability::soldOutItemIds(): array<int>` (manual `is_available = false`, inactive category, or any recipe ingredient with stock_qty < its base_qty for one portion); `Availability::disabledChoiceIds(): array<int>` (choices whose positive adjustments plus the item's recipe cannot be covered); `Availability::assertOrderable(MenuItem $item, array $choiceIds, int $qty): void` throws `ValidationException` 'Cheese Burger is sold out' / 'Extra cheese is not available'.

- [ ] **Step 1: Write the failing tests**
```php
it('marks an item sold out when one ingredient cannot cover one portion')  // mozzarella 0 → Margherita sold out
it('keeps the item available while each ingredient covers a portion')
it('disables a choice whose extra ingredient is out but keeps the item')
it('treats manual unavailable as sold out')
it('rejects ordering more portions than stock covers')                      // cheddar 3, qty 4 Cheese Burger → ValidationException
```
- [ ] **Step 2–4:** FAIL → implement (one query per call, no caching) → PASS. Commit `feat: sold-out availability from stock`.

---

## Milestone 2 · Tables and ordering

### Task 9: Tables and QR codes

Design: `25-tables-all-tables.png`, `25-tables-edit-table.png`, `25-tables-print-qr.png`; recipes `tables_list()`, `table_form()`, `print_qr()`.

**Files:**
- Create: migration `tables` (name unique, area string, seats smallint, qr_token string(32) unique, is_active); `TableController`; pages `tables/index.tsx`, `tables/print.tsx` (A6 tents, 4 per A4, print CSS); QR via `npm i qrcode` rendered client-side to the URL `{APP_URL}/t/{qr_token}`.
- Test: `tests/Feature/TableTest.php`

**Interfaces:**
- Produces: `Table::guestUrl(): string`; `Table::regenerateToken(): void` (32 random url-safe chars, audit 'table.qr_regenerated'); route name `guest.menu` → `/t/{token}`.

- [ ] **Step 1: Write the failing tests**
```php
it('creates a table with a random 32-char token')
it('regenerating the token makes the old QR return 404')
it('refuses to deactivate or delete a table with an open bill')   // → 422 'Table T4 has an open bill'
it('blocks tables pages without master.tables')
```
- [ ] **Step 2–4:** FAIL → implement (seed T1–T12 per `TBL` in build_figcraft.py) → PASS. Commit `feat: tables with QR codes`.

### Task 10: Orders, bills, kitchen flow, void (domain)

**Files:**
- Create: migrations `bills` (number unique, type enum dine_in|takeaway, table_id nullable, guest_name, guest_phone nullable, status enum open|paid|cancelled, business_date date, pickup_number nullable, is_new_table bool, opened_at, closed_at; partial unique index `(table_id) where status='open'`), `orders` (bill_id, number unique, source enum qr|cashier, status enum waiting|pending|cooking|ready|served|picked_up|rejected|voided, idempotency_key uuid unique nullable, reject_reason, created_by nullable, accepted_by, accepted_at, cooking_at, ready_at, done_at), `order_lines` (order_id, menu_item_id, name string, qty smallint, unit_price int, options jsonb (snapshot: group, choice, delta), choice_ids jsonb, note nullable, discount_type nullable enum percent|amount, discount_value int default 0, discount_amount int default 0, payment_id nullable, voided_at, void_reason, voided_by, void_approved_by); models; `app/Services/OrderService.php`; `app/Events/OrderUpdated.php`.
- Test: `tests/Feature/OrderServiceTest.php`

**Interfaces:**
- Consumes: `StockLedger::move`, `Availability::assertOrderable`, `MenuItem::ingredientNeeds`, `Numbers`, `BusinessDay`, `Audit::log`.
- Produces (all transactional, all dispatch `OrderUpdated` after commit):
  - `OrderService::place(array $data, ?User $by, string $idempotencyKey): Order` — `$data` = `{type: dine_in|takeaway, table_id?, guest_name, guest_phone?, lines: [{menu_item_id, qty, choice_ids[], note?}]}`; source `cashier` when `$by` set else `qr`; dine-in attaches to the table's open bill or opens one (`is_new_table` true when opened); prices from DB (`unit_price` = item price + Σ choice deltas); required groups enforced; status `waiting` for qr, `pending` for cashier dine-in (deducts stock), `waiting` for takeaway until paid. Same key → returns the existing order.
  - `OrderService::accept(Order $o, User $by): Order` — waiting→pending, deducts stock (`sale`), no-op if already past waiting.
  - `OrderService::reject(Order $o, User $by, string $reason): Order`.
  - `OrderService::advance(Order $o, string $to, User $by): Order` — pending→cooking→ready→served (dine-in) | picked_up (takeaway); invalid transition → `ValidationException`.
  - `OrderService::voidLines(Order $o, array $lineIds, string $reason, User $by, ?User $approver = null): void` — waiting/pending: needs `pos.void_before_kitchen`, stock back (`return_void`); cooking or later: needs `$approver` with `pos.approve_void` (else `AuthorizationException`), stock stays deducted (already moved as `sale`), so it writes one `waste_void` movement per ingredient with `qty_change` 0 and a note like 'Waste (void) · 2 × Cheese Burger' so Stock History shows it; audit `order.void`. All lines voided → order status voided.
  - `OrderUpdated` broadcasts `{id, number, bill_id, type, table, pickup_number, status, lines}` on `PrivateChannel('kitchen')`, `PrivateChannel('cashier')`, and for takeaway `Channel('queue')` with only `{pickup_number, status}`.

- [ ] **Step 1: Write the failing tests**
```php
it('places a cashier dine-in order on the table open bill and deducts stock')
it('opens one bill per table and flags it as new table')                  // 2 orders T4 → 1 bill, is_new_table true
it('keeps a QR order waiting until accepted, then deducts stock once')    // accept twice → 1 sale movement per ingredient
it('deducts option adjustments')                                          // Cheese Burger + Extra cheese → cheddar −2
it('takes prices from the database, not the request')                     // lines[0].price 1 ignored → unit_price 40000 (35.000 + 5.000)
it('requires required option groups')                                     // Iced Orange without temperature → 422
it('returns the same order for the same idempotency key')
it('allows only forward status changes')                                  // ready → cooking → 422
it('voids a pending line and returns its stock')                          // return_void movement, stock back
it('needs an approver PIN holder to void after cooking and keeps stock')  // no approver → AuthorizationException; approver Owner → waste_void, audit
it('accepts concurrently without crashing when stock runs short')         // two accepts for last portion → both pending, stock −1, item sold out
it('broadcasts pickup number only on the queue channel')                  // Event::fake; payload of queue has no guest_name
```
- [ ] **Step 2–4:** FAIL → implement → PASS. Commit `feat: order domain with stock deduction and void`.

### Task 11: Guest QR ordering (phone)

Not designed as screens: build phone-first pages with the Maple system following the POS look (`13-pos-menu-order-at-cashier.png` product cards, category tiles, order line style). Screens: menu by category (sold-out items greyed, cannot add), item sheet (options, note if allowed, qty), cart sheet, name (required) + phone (optional) form, sent/status page (statuses Waiting → Accepted/Pending → Cooking → Ready → Served, rejection reason), "My table's bill" (lines and running total, read-only).

**Files:**
- Create: `app/Http/Controllers/Guest/GuestOrderController.php`, `resources/js/pages/guest/menu.tsx`, `resources/js/pages/guest/status.tsx`, `resources/js/layouts/guest-layout.tsx`
- Test: `tests/Feature/GuestOrderTest.php`

**Interfaces:**
- Consumes: `OrderService::place` (with `$by = null`), `Availability`.
- Produces: routes `GET /t/{token}` (menu), `POST /t/{token}/orders` (idempotency key, throttle 10/min per token+IP), `GET /t/{token}/orders/{order}` (status, polled every 10 s), `GET /t/{token}/bill`. Guest identity = table token only; an order is visible only through the token of its own table.

- [ ] **Step 1: Write the failing tests**
```php
it('shows the menu for an active table token and 404 for unknown or inactive')
it('places a waiting QR order on that table')                           // name required, phone optional, 08xx/+62 format 9–15 digits
it('rejects a sold-out item and an option id from another item')        // 422, nothing stored
it('does not show another table\'s order or bill')                      // token T1 + order of T4 → 404
it('throttles guest orders')                                            // 11th within a minute → 429
it('never returns other guests\' phone numbers')                        // bill JSON has no guest_phone
```
- [ ] **Step 2–4:** FAIL → implement → PASS. Commit `feat: guest ordering from the table QR`.

### Task 12: POS page (cashier)

Design: `13-pos-menu-order-at-cashier.png`, `13-takeaway-order-at-cashier.png`, `13-pos-menu-incoming-orders.png`, `13-pos-menu-open-bills.png`, `13-ready-to-serve-panel.png`, `13-ready-to-serve-toast.png`, `32-notifications-cashier-popups.png` (popup style); recipes `pos_screen()`, `pos_screens()`, `takeaway_screens()`, `ready_screens()`, `cashier_toasts()`.

**Files:**
- Create: `app/Http/Controllers/PosController.php` (page props), `app/Http/Controllers/OrderController.php` (place, accept, reject, advance, void), `resources/js/pages/pos/index.tsx` + components `resources/js/components/pos/{menu-grid,order-summary,incoming-orders,open-bills,ready-to-serve,void-dialog}.tsx`, Echo setup `resources/js/echo.ts`; install Reverb (`php artisan install:broadcasting`), `routes/channels.php`.
- Test: `tests/Feature/PosTest.php`

**Interfaces:**
- Consumes: `OrderService`, `Availability`, `OrderUpdated`.
- Produces: routes `POST /orders` (`pos.order`), `POST /orders/{o}/accept` + `/reject` (`pos.accept_qr`), `POST /orders/{o}/status` (`pos.mark_served` for served/picked_up, `kitchen.update` for cooking/ready), `POST /orders/{o}/void` (`pos.void_before_kitchen`; body `approver_username` + `approver_pin` when needed); channel auth: `kitchen` → `kitchen.view`, `cashier` → `pos.order`.

- [ ] **Step 1: Write the failing tests**
```php
it('serves the POS page with categories, items, sold-out ids, incoming, open bills and ready orders') // as Kasir 200, as Dapur 403
it('authorises each order action by its permission')        // Dapur POST /orders → 403; Kasir accept → 200
it('voids after cooking only with a valid approver PIN')    // wrong approver PIN → 422 'Approver PIN is incorrect'; Kasir approver without pos.approve_void → 403
it('authorises private channels by permission')             // /broadcasting/auth kitchen as Kasir → 403, as Dapur 200
```
- [ ] **Step 2:** FAIL. **Step 3:** Implement page per design: categories + search, product cards with Add (opens option sheet when the item has groups), order summary (dine-in: pick table; takeaway: name + optional phone), per-line note, Incoming tab with Accept/Reject (reason select: Item sold out / Table is wrong / Duplicate order / Other), Open bills tab (per table, total so far), Ready to serve panel with Served / Picked up; Echo listeners refresh with Inertia partial reloads; sound + popup for new QR order and ready (popup style from page 32). Buttons that post money/stock disable while submitting.
- [ ] **Step 4:** PASS. Commit `feat: cashier POS with incoming orders, open bills and ready to serve`.

### Task 13: Kitchen Display and TV queue

Design: `15-kitchen-display-columns.png`, `15-kitchen-display-new-order.png`, `11-queue-monitor-tv-1920-fullscreen.png`; recipes `kds_screen()`, `queue_screens()`.

**Files:**
- Create: `app/Http/Controllers/KitchenController.php`, `app/Http/Controllers/QueueController.php`, `resources/js/pages/kitchen/index.tsx`, `resources/js/pages/queue/index.tsx`, `resources/js/components/maple/kitchen-ticket.tsx`
- Test: `tests/Feature/KitchenTest.php`

**Interfaces:**
- Consumes: `OrderService::advance`, `OrderUpdated`, setting `kitchen_late_minutes`, `queue_display_token`.
- Produces: `GET /kitchen` (`kitchen.view`), `GET /queue?token=` (public, 404 on wrong token; shows takeaway pickup numbers in Preparing / Ready).

- [ ] **Step 1: Write the failing tests**
```php
it('lists pending, cooking and ready orders with lines, options and notes for Dapur')
it('marks tickets late after kitchen_late_minutes')       // pending_at 13 min ago → late true
it('shows the queue only with the right token and only pickup numbers')
```
- [ ] **Step 2–4:** FAIL → implement (three columns, Start / Ready buttons, filter All / Dine in / Takeaway, new-order sound + highlighted ticket, tablet portrait = single scrolling column; TV page 1920×1080) → PASS. Commit `feat: kitchen display and takeaway queue screen`.

---

## Milestone 3 · Money

### Task 14: Shifts and dashboard

Design: `12-dashboard-before-clock-in.png`, `12-dashboard-shift-active.png`, `17-shift-logs-clock-in.png`, `17-shift-logs-close-shift.png` (dialogs only); recipes `dashboard_screens()`, `r_shift()`, shift dialogs in `shift_screens()`.

**Files:**
- Create: migrations `shifts` (opened_by, opened_at, opening_cash int, idempotency_key uuid unique, closed_by, closed_at, counted_cash, expected_cash, difference, close_note; partial unique index `(1) where closed_at is null` → one open shift), `payment_methods` (name, is_cash, is_active; seed Cash active, QRIS and Debit inactive); `app/Services/ShiftService.php`; `ShiftController`, `DashboardController`, `resources/js/pages/dashboard.tsx`.
- Test: `tests/Feature/ShiftTest.php`

**Interfaces:**
- Produces: `ShiftService::open(User $by, int $openingCash, string $key): Shift`; `ShiftService::current(): ?Shift`; `ShiftService::expectedCash(Shift $s): int` = opening + Σ cash payments total − Σ cash refunds in that shift; `ShiftService::close(Shift $s, User $by, int $counted, ?string $note): Shift` (note required when difference ≠ 0; audit 'shift.closed').

- [ ] **Step 1: Write the failing tests**
```php
it('opens one shift at a time')                              // second open → 422 'A shift is already open'
it('returns the same shift for the same idempotency key')
it('computes expected cash from opening, cash payments and refunds')   // 500.000 + 162.800 − 60.000 = 602.800
it('requires a note when the count does not balance')
it('requires pos.shift')                                     // Dapur → 403
it('shows today\'s orders, sales and kitchen counts on the dashboard by business day')
```
- [ ] **Step 2–4:** FAIL → implement (dashboard: shift control, today's orders / revenue / kitchen status cards, sales by hour; Hero banner as a static image for now) → PASS. Commit `feat: cash shifts and dashboard`.

### Task 15: Payment, split bill, discounts

Design: `33-pos-menu-payment-with-discount.png` (fields per item + whole bill), `13-pos-menu-payment-cash.png`, `13-pos-menu-split-bill-by-item.png`, `13-pos-menu-split-by-item-pay-on-a-guest-opens-payment-for-that-share.png`, `13-pos-menu-split-by-item-all-shares-paid-bill-closed.png`, `13-takeaway-paid.png`; recipes `pay_with_discount()`, `pay_dialog()`, split screens in `pos_screens()`.

**Files:**
- Create: migration `payments` (bill_id, shift_id, payment_method_id, user_id, idempotency_key uuid unique, subtotal int, bill_discount_type nullable, bill_discount_value int, bill_discount_amount int, tax int, service int, rounding int, total int, received int, change int, refunded_at, refunded_by, refund_approved_by, refund_reason, created_at); `app/Services/BillMath.php`; `app/Services/PaymentService.php`; `PaymentController`; `resources/js/components/pos/payment-dialog.tsx`.
- Test: `tests/Unit/BillMathTest.php`, `tests/Feature/PaymentTest.php`

**Interfaces:**
- Produces:
  - `BillMath::lineDiscount(int $lineAmount, ?string $type, int $value): int` (percent: floor(amount × value / 100); amount: value; throws `InvalidArgumentException` when percent > 100 or amount > lineAmount or value < 0).
  - `BillMath::quote(array $lines, ?string $billType, int $billValue, int $taxRate, int $serviceRate, int $rounding): array{subtotal:int, bill_discount:int, service:int, tax:int, rounding:int, total:int}` where `$lines` = `[['amount'=>int, 'discount'=>int]]`; order: Σ(amount − discount) → − bill discount → + service on that → + tax on (that + service) (floor) → round to nearest `$rounding` (half up) → never below 0.
  - `PaymentService::pay(Bill $bill, array $lineIds, array $lineDiscounts, ?array $billDiscount, int $received, string $key, User $by): Payment` — needs an open shift, `pos.order`, discounts need `pos.discount`; lines must belong to the bill, be unpaid and not voided; stores line discounts on `order_lines`, sets `payment_id`; `received` ≥ total (cash); bill becomes `paid` when no unpaid non-voided line remains; takeaway: paying moves its orders waiting→pending (stock) and assigns `pickup_number`.
  - Route `POST /bills/{bill}/payments`.

- [ ] **Step 1: Write the failing tests**
```php
// BillMathTest
it('follows the design example')   // lines [70000 disc 7000, 50000, 28000], bill 10% → subtotal 141000, bill_discount 14100, tax 12690, rounding 10, total 139600
it('never goes below zero')        // 100% on every line and the bill → total 0, tax 0
it('rejects percent above 100 and amount above the line')
it('rounds half up to the nearest 100') // 12345 → 12300; 12350 → 12400
// PaymentTest
it('pays the whole bill in cash and returns change')                    // received 150000 for 139600 → change 10400, bill paid
it('splits by item: first payment leaves the bill open, last closes it')
it('ignores discount amounts sent by the browser and recomputes')        // client total 1 → stored total from BillMath
it('rejects a payment without an open shift')                           // 422 'Open a shift first'
it('rejects received below total')
it('records one payment for the same idempotency key')
it('needs pos.discount to apply any discount')                          // role without it → 403
it('pays a takeaway first, then sends it to the kitchen with T-001')     // orders pending, stock deducted, pickup T-001
it('rejects lines from another bill, paid or voided lines')
```
- [ ] **Step 2–4:** FAIL → implement (dialog: per-item rows with a discount field accepting `10%` or `7.000`, whole-bill field, split mode = tick lines per guest, cash received with quick amounts Exact / 50.000 / 100.000, change, Pay button disabled while submitting) → PASS. Commit `feat: cash payment with split bill and discounts`.

### Task 16: Receipt and cancel a paid takeaway

Design: receipt in `31-settings-printer-receipt.png` (right side), recipe `receipt_paper()`.

**Files:**
- Create: `app/Http/Controllers/ReceiptController.php`, `resources/js/pages/receipts/show.tsx` (print CSS for 80 mm / 58 mm from setting `paper_width`, auto `window.print()` after payment), route `POST /payments/{payment}/refund` in `PaymentController`.
- Test: `tests/Feature/ReceiptTest.php`, `tests/Feature/RefundTest.php`

**Interfaces:**
- Consumes: `PaymentService`, `OrderService::voidLines`, `ShiftService::expectedCash`.
- Produces: `GET /payments/{payment}/receipt` (`pos.order`); `PaymentService::cancelTakeaway(Payment $p, string $reason, User $by, User $approver): void` — only for a takeaway whose orders are all still pending; approver needs `pos.approve_refund`; voids the lines (stock returned), sets `refunded_*`; refund lowers expected cash; audit 'payment.refunded'.

- [ ] **Step 1: Write the failing tests**
```php
it('renders the receipt with outlet info, lines, discounts, tax, rounding, total, cash and change')
it('cancels a paid takeaway while pending with an approver PIN and returns stock')
it('refuses to cancel once the kitchen started cooking')   // 422 'The kitchen already started this order'
it('lowers expected cash by the refund')
```
- [ ] **Step 2–4:** FAIL → implement → PASS. Commit `feat: printable receipt and paid takeaway cancel`.

---

## Milestone 4 · Proof and deploy

### Task 17: Demo data and audit view

**Files:**
- Modify: `database/seeders/DemoSeeder.php` (users from `USERS` in build_figcraft.py: hendra Owner, tazrin/rafi/nadia Kasir, budi/sari Dapur, all PIN 123456 in local only; ingredients from `INGR`, suppliers from `SUP`, tables `TBL`, menu + recipes + options from Task 7)
- Test: `tests/Feature/DemoSeederTest.php`

- [ ] **Step 1:** Test `it('seeds a usable demo outlet')`: 6 users, 12 tables, ≥ 8 menu items with recipes, stock > 0 via a seeded posted goods receipt (ledger rows exist). **Step 2–4:** FAIL → implement → PASS. Commit `chore: demo seed data`.

### Task 18: End-to-end browser tests and responsive screenshots

**Files:**
- Create: `tests/Browser/DineInFlowTest.php`, `TakeawayFlowTest.php`, `VoidFlowTest.php`, `SecurityFlowTest.php`, `ResponsiveTest.php`

- [ ] **Step 1:** Write the tests (Pest browser, `RefreshDatabase` + `DemoSeeder`):
  - DineIn: phone viewport 390×844 guest opens `/t/{T4}`, adds Iced Orange (Iced) + Cheese Burger (Extra cheese), name "Rina", sends → as tazrin (1024×768) accepts → as budi starts and readies → tazrin serves → splits: pays Rina's lines with 10% item discount and 10% bill discount in cash → receipt shows the totals from BillMath → second guest pays the rest → bill closed; cheddar stock dropped by 2.
  - Takeaway: tazrin creates takeaway for "Dimas", pays cash → `/queue?token=` shows T-001 in Preparing → ready → shows in Ready → Picked up removes it.
  - Void: void a pending line (stock back) and a cooking line with hendra's PIN (Stock History shows Waste (void)).
  - Security: tazrin visits `/users` → 403 page; guest of T1 opens T4 bill URL → 404; double-click Pay → one payment row.
  - Responsive: screenshots (`->screenshot()`) of login, dashboard, POS, payment dialog, kitchen, menu list, ingredients, goods receipt form, tables, users at 1024×768, 768×1024 and 1440×900; guest menu + status at 390×844; assert no horizontal page overflow (`document.documentElement.scrollWidth <= innerWidth`) on staff screens at 768 and above.
- [ ] **Step 2:** Run `php artisan test tests/Browser` → fix what fails (fixes go in the owning code, not the test). **Step 3:** Commit `test: end-to-end flows and responsive checks`.

### Task 19: Docker image for Dokploy

**Files:**
- Create: `docker/Dockerfile` (php:8.4-fpm-alpine + nginx + node build stage; extensions pdo_pgsql, intl, gd, pcntl, opcache), `docker/nginx.conf`, `docker/entrypoint.sh` (`php artisan migrate --force`, config/route/view cache), `compose.dokploy.yml` (services `web`, `reverb` (`php artisan reverb:start`), `queue` (`php artisan queue:work`), `scheduler` (`php artisan schedule:work`), `postgres:17` with a volume), `docs/deploy.md` (Dokploy steps, env vars, Traefik websocket route for Reverb, daily `pg_dump` backup)

- [ ] **Step 1:** `docker compose -f compose.dokploy.yml up --build -d` locally → `curl -s localhost:8080/up` returns 200 and `/login` renders; `docker compose ... logs reverb` shows it listening. **Step 2:** Commit `chore: docker image and Dokploy compose`.

### Task 20: Phase review

- [ ] **Step 1:** Run the full suite `php artisan test` and `npm run build` → green.
- [ ] **Step 2:** Run the `security-review` skill on the branch and fix confirmed findings (each fix with a test).
- [ ] **Step 3:** Run `ponytail:ponytail-review` on the branch; apply deletions/simplifications that keep tests green.
- [ ] **Step 4:** `superpowers:verification-before-completion`: paste test output; commit `chore: phase 1 review fixes`.
