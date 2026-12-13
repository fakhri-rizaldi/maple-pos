# Design Fidelity Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. **Every implementer also uses the `ponytail:ponytail` skill (level full) while writing code.**

**Goal:** Make every Phase 1 screen that has a FigCraft design look exactly like it (layout + atomic components), proven by automated visual diffs, and replace "follow the OS" dark mode with a Light/Dark choice in Settings.

**Architecture:** 1× reference PNGs exported from FigCraft plus a manifest drive a Pest browser helper that screenshots each route at the design viewport with deterministic test data, masks unfixable regions, and compares with `pixelmatch`. Work goes bottom-up: harness → theme → icons → atomic components → app shell → screen groups.

**Tech Stack:** Laravel + Inertia React + TypeScript + Tailwind v4 + shadcn, Pest 4 browser (Playwright 1.63.0), `pixelmatch` + `pngjs` (dev), FigCraft live via the figcraft-fast CLI (`~/.claude/skills/figcraft-fast/scripts/fclib.py`).

**Spec:** `docs/superpowers/specs/2026-12-13-design-fidelity-design.md` (read it first, especially §3 rules and §7 decisions).

## Global Constraints

- Branch `design-fidelity` (from `development`); no AI attribution in commits; never push (the controller pushes/PRs at the end with the user's OK).
- English UI/code. All 228 existing tests stay green; new fidelity tests are in the Pest group `fidelity` and run in `php artisan test`.
- Exact values come from `~/Project/maple-design-system-work/figcraft/build_figcraft.py` (renderers `r_*`, screen functions) and FigCraft variables; never guess a size, gap, radius, colour or font weight.
- **Data may differ** in the app; fidelity tests use `FidelitySeeder` (design sample content, same row/card counts). Masks only for clock time, dates, QR codes and regions hidden by the rule below.
- **Elements of features that do not exist are not rendered** (notification bell, header search, banner carousel dots, QRIS/Debit payment options while inactive, split-equally, nav items of later modules, Users "default shift / days off / effective from", Goods Receipt "Suggested to buy"). In diffs those regions are masked; the remaining layout must still match (no gaps left behind are allowed only where the design itself has space).
- Elements of existing features missing today are **built** (e.g. Dashboard Recent orders, stat-card "vs yesterday", banner title/text/button).
- Diff gate: pixelmatch `threshold: 0.1`, `includeAA: false`; ratio = differing ÷ unmasked pixels; **≤ 1%** per screen; a screen may go to at most 2% only for font rasterisation, with the reason in the manifest.
- Theme: default light; cookie `appearance` = `light|dark` (not HTTP-only); no OS detection anywhere; guest pages and `/queue` always light.
- Accessibility never cut: icon-only buttons keep `aria-label`; text contrast ≥ WCAG AA in both themes.

## Review Focus

1. Screenshots taken before Poppins finished loading (flaky diffs) → the helper waits for `document.fonts.ready` and network idle (Task 1).
2. Dark theme hides text (token not mapped in `.dark`) → Task 2 screenshots every staff screen in dark and asserts no element with contrast < 3:1 on main text via an axe-core-lite check of computed colours on sampled nodes.
3. Replacing lucide icons drops accessible names on icon-only buttons → Task 3 test asserts every `button:has(svg):not(:has(span))` on staff pages has an `aria-label`.
4. Hiding an element leaves a layout hole (e.g. header gap where search was) → each screen task's diff covers it (masked region is only the hidden element's box, neighbours must match).
5. Dapur opens Settings and can reach outlet/printer forms → Task 2 tests: Dapur sees only Appearance, PUT outlet/printer fields → 403.

## Screens in scope (reference keys)

`login-desktop-default`, `login-desktop-error`, `login-tablet-default`, `dashboard-before-clock-in`, `dashboard-shift-active`,
`pos-order-at-cashier`, `pos-takeaway-order-at-cashier`, `pos-incoming-orders`, `pos-open-bills`, `pos-ready-panel`, `pos-ready-toast`,
`pos-payment-cash`, `pos-payment-with-discount`, `pos-split-by-item`, `pos-split-pay-share`, `pos-split-all-paid`, `pos-takeaway-paid`,
`menu-all-items`, `menu-add-item`, `menu-edit-details`, `menu-edit-recipe`, `kitchen-columns`, `kitchen-new-order`, `queue-tv`,
`ingredients-all`, `ingredients-edit`, `suppliers-all`, `suppliers-detail`, `users-all`, `users-edit`, `users-reset-pin`,
`access-roles`, `access-add-role`, `tables-all`, `tables-edit`, `tables-print`, `goods-receipts-all`, `goods-receipts-new`,
`stock-history`, `settings-general`, `settings-printer-receipt`.
Out of scope (feature not built): payment QRIS/Debit, split equally, settings banner/slide, bundles, queue in-app 1440 page.

---

### Task 0: Reference export (hard gate)

**Files:** Create `docs/design/1x/*.png`, `docs/design/1x/manifest.json`, `scripts/export-design.py` (kept for re-export).

**Interfaces — Produces:** `manifest.json` = `{ "<key>": { "frame": "<FigCraft frame name>", "page": "<FigCraft page>", "viewport": [w, h], "route": "/path", "state": "<how to reach it>", "masks": [[x, y, w, h], …], "threshold": 0.01 } }`; one PNG per key at 1× (exact viewport size, cropped to the frame).

- [ ] **Step 1:** Check FigCraft live: `lsof -nP -iTCP:7979 -sTCP:LISTEN` and that document "Maple Design System" is open (`fclib.f.cmd('doc.list')`). If not running, STOP with NEEDS_CONTEXT (do not upscale 0.5× PNGs).
- [ ] **Step 2:** Write `scripts/export-design.py` using fclib (`export([node_id], path, 1)`) and `~/Project/maple-design-system-work/figcraft/build-state.json` (units → screen frames) to export the keys above plus every component set block (`sets[*].block` → `docs/design/1x/components/<name>.png`). Frames that include an overlay (dialogs/side panels) export the whole screen frame.
- [ ] **Step 3:** Fill the manifest: viewport = frame size; route + state; masks for clock/date/QR/hidden-element boxes (measured from the frame's layer tree via `get(node)` absoluteBounds — the masked box is exactly the hidden layer's bounds).
- [ ] **Step 4:** Verify: every key has a PNG whose size equals its viewport. Commit `chore: 1x design references and manifest`.

### Task 1: Visual diff harness, fidelity data, Login calibration

**Files:** Create `scripts/visual-diff.mjs`, `tests/Browser/Support/Fidelity.php`, `database/seeders/FidelitySeeder.php`, `tests/Browser/Fidelity/LoginFidelityTest.php`; Modify `package.json` (devDeps `pixelmatch`, `pngjs`), `tests/Pest.php` (group), `.gitignore` (`tests/Browser/Fidelity/diffs/`), login page/components as needed.

**Interfaces — Produces:**
- `node scripts/visual-diff.mjs <ref.png> <actual.png> <masks.json> <out-diff.png>` → prints JSON `{"ratio": 0.0042, "different": 123, "compared": 29000}`; exits 1 on size mismatch.
- `Fidelity::assertMatches($page, string $key): void` — sets viewport from the manifest, waits for `document.fonts.ready` + network idle, screenshots full viewport, runs visual-diff, saves the diff to `tests/Browser/Fidelity/diffs/<key>.png`, fails with the ratio and diff path if `ratio > threshold`.
- `FidelitySeeder` — seeds the design sample world: users (Tazrin Nahar Kasir/Admin as in header, Hendra Owner, …), the 8 menu items with the design's names/prices/photos, tables T1–T12, ingredients/suppliers rows as in INGR/SUP, orders/bills needed by POS/Kitchen/Dashboard designs (counts equal to the designs). Methods per state are allowed: `FidelitySeeder::state(string $key): void`.

- [ ] **Step 1:** Write `LoginFidelityTest` for `login-desktop-default`, `login-desktop-error`, `login-tablet-default` (group `fidelity`) calling `Fidelity::assertMatches`.
- [ ] **Step 2:** Run → FAIL (shows current ratios; record them in the report — this is the calibration baseline).
- [ ] **Step 3:** Fix the login page to the design (logo option A, sizes, spacing, PIN cells, error alert, hero photo panel, footer copy) until ≤ 1%. If font rasterisation alone keeps it above 1%, set that key's threshold ≤ 2% with the reason.
- [ ] **Step 4:** Full suite green. Commit `test: visual diff harness and login fidelity`.

### Task 2: Theme — light/dark in Settings

**Files:** Modify `resources/views/app.blade.php`, `resources/js/hooks/use-appearance.tsx`, `app/Http/Middleware/HandleAppearance.php`, `resources/js/pages/settings/index.tsx`, `app/Http/Controllers/SettingController.php`, `routes/web.php`, `app/Http/Middleware/HandleInertiaRequests.php` (nav), `resources/js/components/ui/sonner.tsx`; Test `tests/Feature/AppearanceTest.php`, `tests/Browser/DarkThemeTest.php`.

**Interfaces — Produces:** cookie `appearance` (`light`|`dark`, default `light`, 1 year); `POST /settings/appearance` (any signed-in user) `{appearance: 'light'|'dark'}`; `Appearance` section on `/settings` visible to all roles.

- [ ] **Step 1: Failing tests:** `it('renders light by default and never reads the OS')` (no `prefers-color-scheme` script in the HTML; `<html>` has no `dark` class without the cookie); `it('applies dark from the cookie on first paint')`; `it('lets Dapur open Settings but only Appearance')` (props contain no outlet/printer sections for Dapur; PUT outlet field → 403); `it('saves the appearance choice')` (cookie set, value validated `in:light,dark`); `it('keeps guest and queue pages light')`; Browser `DarkThemeTest`: every staff route at 1440 in dark has no main-text node with contrast < 3:1 (computed colours of sampled text nodes vs their background).
- [ ] **Step 2–4:** FAIL → implement (remove `system` mode and the inline OS script; Settings › Appearance with a segmented Light/Dark control from the kit; sidebar shows Settings for every role) → PASS. Commit `feat: light/dark appearance in Settings`.

### Task 3: Design icon set

**Files:** Create `resources/js/components/icons/*` (one file exporting `Icon` components generated from `ICONS` in build_figcraft.py, `currentColor`, stroke widths as in the design), `scripts/generate-icons.py`; Modify every component/page that uses a lucide icon where the design shows its own icon.

**Interfaces — Produces:** `import { HomeIcon, CartIcon, … } from '@/components/icons'` — props `{ size?: number; className?: string; filled?: boolean }`, default size 20, `aria-hidden` true.

- [ ] **Step 1:** Test `tests/Browser/IconA11yTest.php`: on each staff page every icon-only button has an accessible name.
- [ ] **Step 2–4:** Generate icons, replace usages, keep lucide only where the design has no equivalent (list them in the report), PASS. Commit `feat: use the design's icon set`.

### Task 4: Atomic components parity

**Files:** Modify `resources/js/components/ui/*`, `resources/js/components/maple/*`, `resources/js/pages/dev/kit.tsx`; Create `tests/Browser/Fidelity/ComponentFidelityTest.php`; manifest entries `component-<name>` with `route: "/dev/kit?set=<name>"`.

**Interfaces — Produces:** `/dev/kit?set=<name>` renders only that component set, laid out like its FigCraft block (same variant grid, same canvas size and background).

- [ ] **Step 1:** Fidelity tests for the sets used by Phase 1 screens: Button, Icon Button, Badge, Avatar, Checkbox, Radio, Switch, Input, Textarea, Select, Search Bar, PIN Input, Quantity Stepper, Image Upload, Tabs, Pagination, Table Row, Stat Card, Card, Page Header, Empty State, Toast, Dialog, Logo, Nav Item, Nav Group, Nav Sub Item.
- [ ] **Step 2–4:** FAIL → match each component to its renderer values → PASS (≤ 1%). Commit per family (`fix: button and badge match the design`, …).

### Task 5: App shell

**Files:** Modify `resources/js/components/app-sidebar.tsx`, `app-header` / layout files, `page-header`, `resources/css/app.css` (page background, content max widths), `HandleInertiaRequests` nav labels/icons/order.

- [ ] **Step 1:** Fidelity tests using `dashboard-before-clock-in` with masks on the content area (shell only) at 1440 and the collapsed/sheet variants at 1024/768 against the Sidebar component set references.
- [ ] **Step 2–4:** FAIL → match (logo lockup, item heights, group indent, active state, header height/title/user block; no search, no bell) → PASS. Commit `fix: app shell matches the design`.

### Task 6: Dashboard

**Files:** Modify `resources/js/pages/dashboard.tsx`, `app/Http/Controllers/DashboardController.php`; Test `tests/Feature/DashboardTest.php` (extend), `tests/Browser/Fidelity/DashboardFidelityTest.php`.

**Interfaces — Produces:** props `recent_orders: [{number, table_or_pickup, guest, items, total, status, time}]` (latest 6 by business day, `reports.orders` or `pos.order`), each stat card `{value, change_pct|null}` where change = vs the same window yesterday (business day).

- [ ] **Step 1:** Feature tests: recent orders newest first, max 6, today's business day only; change_pct = round((today − yesterday) ÷ yesterday × 100, 1), null when yesterday is 0; revenue still only for `reports.sales`. Fidelity: `dashboard-before-clock-in`, `dashboard-shift-active`.
- [ ] **Step 2–4:** FAIL → build (banner with title/text/button to POS, no dots; cards per design; recent orders table; layout grid as design) → PASS. Commit `feat: dashboard matches the design`.

### Task 7: POS and payment

**Files:** Modify `resources/js/pages/pos/index.tsx`, `resources/js/components/pos/*`, `payment-dialog.tsx`; Test `tests/Browser/Fidelity/PosFidelityTest.php` (+ feature tests only if data changes).

- [ ] **Step 1:** Fidelity tests for every `pos-*` key (states created through `FidelitySeeder::state()` and UI actions: open dialog, tick split lines, etc.).
- [ ] **Step 2–4:** FAIL → match (product cards, category tiles, order summary, incoming/open bills/ready panels, toast, payment dialog with only Cash shown, split-by-item states, discount fields) → PASS. Commit `fix: POS and payment match the design`.

### Task 8: Menu List and panels

**Files:** `resources/js/pages/menu/index.tsx` and its panels; Fidelity test for `menu-*` keys. The Options tab (not designed) uses the same row style as Recipe and is excluded from diffs.
- [ ] Steps 1–4 as above. Commit `fix: menu list matches the design`.

### Task 9: Kitchen Display and TV queue

**Files:** `resources/js/pages/kitchen/index.tsx`, `components/maple/kitchen-ticket.tsx`, `resources/js/pages/queue/index.tsx`; Fidelity tests `kitchen-columns`, `kitchen-new-order` (1280×800), `queue-tv` (1920×1080). The sound banner is masked (it is an addition for browsers' autoplay rule).
- [ ] Steps 1–4. Commit `fix: kitchen display and TV queue match the design`.

### Task 10: Ingredients and Suppliers

**Files:** `resources/js/pages/ingredients/index.tsx`, `resources/js/pages/suppliers/index.tsx`; Fidelity `ingredients-*`, `suppliers-*` (supplier detail: the "ingredients and last prices" table is shown — data exists via goods receipts; build it if missing, with a feature test).
- [ ] Steps 1–4. Commit `fix: ingredients and suppliers match the design`.

### Task 11: Users and User Access

**Files:** `resources/js/pages/users/index.tsx`, `resources/js/pages/access/index.tsx`; Fidelity `users-*`, `access-*` (Users edit panel: shift fields hidden → masked region).
- [ ] Steps 1–4. Commit `fix: users and user access match the design`.

### Task 12: Tables and QR print

**Files:** `resources/js/pages/tables/index.tsx`, `tables/print.tsx`; Fidelity `tables-*` (QR images masked).
- [ ] Steps 1–4. Commit `fix: tables match the design`.

### Task 13: Goods Receipt and Stock History

**Files:** `resources/js/pages/goods-receipts/*`, `resources/js/pages/stock/history.tsx`; Fidelity `goods-receipts-*` ("Suggested to buy" masked), `stock-history`.
- [ ] Steps 1–4. Commit `fix: goods receipt and stock history match the design`.

### Task 14: Settings and receipt

**Files:** `resources/js/pages/settings/index.tsx`, `resources/js/pages/receipts/show.tsx`; Fidelity `settings-general`, `settings-printer-receipt` (Appearance section from Task 2 is an addition → masked; section list items of later sections hidden → masked). The receipt page's 80 mm paper must match the preview on `settings-printer-receipt` (diff of the paper region).
- [ ] Steps 1–4. Commit `fix: settings and receipt match the design`.

### Task 15: Fidelity report and full verification

**Files:** Create `docs/design/1x/REPORT.md` (table: key → ratio → threshold → notes on masks/intentional differences).
- [ ] **Step 1:** `npm run build`, `php artisan test` (all groups), `npx tsc --noEmit` → green; generate the report from the last run.
- [ ] **Step 2:** Commit `docs: design fidelity report`.
