# R6 stage 4 · Master & settings pages on a tablet Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** The Owner's master and settings pages (Menu items/bundles/discounts, Ingredients, Suppliers, Users, Access, Parameters, Tables, Operating costs, Customers, Settings) are fully usable on a tablet (744 px+) and don't break on a 375 px phone.

**Architecture:** No new components. Reuse stage 1–3 pieces: the `pos-touch` utility on each page root (40 px below 1280), `Table`'s built-in `scroll-cue` wrapper, and the menu page's existing `max-sm:` filter-row pattern. Wide master tables keep **sideways scroll inside their own box + cue** (no cards): every non-archived row already opens its edit sheet on tap (`TableRow onOpen`), the hidden columns are read-only text, and cards for four ~650-line pages would cost far more for little gain.

**Tech:** Laravel 12, Inertia React/TS, Tailwind v4, shadcn, Pest 4 + browser plugin.

**Spec:** R6 item 4 (docs/superpowers/specs/2026-12-18-revisi-mentor-design.md), mentor note #17 (docs/revisi/2026-12-17-presentasi-mentor.md), audit docs/superpowers/plans/2026-12-20-r6-admin-audit.md. Controller ruling: tablet 744 px+ fully usable; ≥1280 unchanged; 375 px must not break (no sideways page scroll, primary actions reachable, wide tables scroll in their own cued box) but need not be optimised.

## Global Constraints
- Branch `rev/r6-mobile-admin` from `development`. No AI attribution lines in commits. Do not push.
- ≥1280 unchanged: every new class is `max-xl:` / `max-sm:` or inside `pos-touch` (which only acts below 1280). 1440 fidelity green with **no new masks**.
- Touch targets ≥ 40 px below 1280 (switches/checkboxes keep their own size; inline text links in prose exempt). No sideways page scroll at 744 and 375. Sheets/dialogs keep their current widths and margins.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests. Docker `docker compose up -d db`; never migrate:fresh/refresh/reset/db:wipe/db:seed against the dev DB.
- UI copy unchanged. Keyboard + accessible names unchanged.

## Review Focus
1. Anything changing at ≥1280: a class without `max-xl:`/`max-sm:`, `pos-touch` selector growth leaking to desktop, fidelity diffs (Menu, Inventory, Access, Parameters, Tables, Settings, Customers).
2. `pos-touch` growing a control so its row/card overflows (Tables QR cards at 800 with 3 cols, Parameters 52 px rows, Settings logo slots, menu 72 px rows).
3. `a[data-slot=button]` added to `pos-touch` changes stage 1–3 surfaces (POS, KDS, GR, opname) — must only grow links to 40 px below 1280, nothing else.
4. Table cue widened to `max-xl:` must not fade non-scrolling tables (cue is a scroll-timeline mask: inactive when nothing scrolls) or any stage 1–3 table that is now a card list.
5. Settings: Open days must be togglable for all 7 days at 375–1279 and the section nav must stay reachable; the 1440 side-nav layout must be untouched.

---

### Task 1: Touch sizing on every master page (reviewed)
**Files:** `resources/css/app.css` (`pos-touch`), page roots: `pages/menu/index.tsx` (Items view root), `components/menu/bundle-list.tsx`, `pages/ingredients/index.tsx`, `pages/suppliers/index.tsx`, `pages/users/index.tsx`, `pages/access/index.tsx`, `pages/parameters/index.tsx`, `pages/tables/index.tsx`, `pages/costs/index.tsx`, `pages/costs/shared.tsx`, `pages/customers/index.tsx`, `pages/settings/index.tsx`; new `tests/Browser/TabletAdminTest.php`.
- Add `pos-touch` to each page's outer `flex flex-1 flex-col gap-5 px-4 …` div (discount-list already has it — copy that).
- `pos-touch` selector: add `a[data-slot=button]` to the min-height list (covers `Button asChild` links: Ingredients "Stock Opname", Tables "Manage areas"). Nothing else in the utility changes.
- Suppliers WhatsApp link (`size-6`, suppliers/index.tsx ~:191): add `max-xl:size-10`.
- Parameters group list buttons (36 px): covered by `pos-touch` (they are `button`s) — verify, no extra class.
- Tests (`TabletAdminTest.php`, reuse `NO_OVERFLOW`-style consts with `:not(.sr-only)`): at 800×1280 and 1024×768 for each of `/menu`, `/menu?view=bundles`, `/ingredients`, `/suppliers`, `/users`, `/access`, `/parameters`, `/tables`, `/reports/costs`, `/customers`, `/settings`: no sideways scroll; every visible `main button:not([role=switch],[role=checkbox]), main [role=tab], main a[data-slot=button], main input:not([type=checkbox],[type=radio],.sr-only)` outside table scrollers is ≥ 39.5 px tall; icon-only buttons ≥ 39.5 wide; Suppliers `[aria-label^="WhatsApp "]` ≥ 40×40. One 1440 check: Add buttons still 38 px, tabs 28 px.
- Commit `feat(tablet): 40px touch targets on master and settings pages`.

### Task 2: Wide master tables signal their sideways scroll on tablets (reviewed)
**Files:** `resources/js/components/ui/table.tsx` (wrapper `max-md:scroll-cue` → `max-xl:scroll-cue`), `tests/Browser/TabletAdminTest.php`.
- Decision per table (audit "Wide tables"): Menu items, Ingredients, Suppliers, Users, Parameters → **keep scroll + cue**, no cards, no column hiding. Row tap opens the edit sheet (already); Delete / Restore / Reset PIN / WhatsApp stay in the last column, reached by scrolling the table box.
- Only the cue breakpoint changes; the wrapper, colgroups and cells are untouched.
- Tests at 800×1280 and 1024×768 on `/menu`, `/ingredients`, `/suppliers`, `/users`, `/parameters`: table wrapper `scrollWidth > clientWidth` and its computed `mask-image` is not `none`; after `scrollLeft = scrollWidth` the first row's `Edit …` button is inside the viewport and clickable (sheet opens); tapping a row's name cell opens its edit sheet (`[role=dialog]` visible, sheet left ≥ 144 px at 744, i.e. page still shows); at 1440 the wrapper `mask-image` is `none`.
- Commit `feat(tablet): scroll cue on wide master tables below 1280`.

### Task 3: Settings, Ingredients and Users layouts that clip controls (reviewed)
**Files:** `resources/js/pages/settings/index.tsx` (outer `md:flex-row` ~:195, nav ~:196, Open days ~:312-333), `resources/js/pages/ingredients/index.tsx` (header ~:108, filter row ~:145), `resources/js/pages/users/index.tsx` (header ~:79, filter row ~:109), `tests/Browser/TabletAdminTest.php`.
- Settings: side nav only from xl — outer `md:flex-row` → `xl:flex-row`, nav `md:w-[260px] md:flex-col` → `xl:w-[260px] xl:flex-col`; below xl the nav is the existing horizontal strip, add `max-xl:scroll-cue [scrollbar-width:none]`. Open days: the group gets `min-w-fit` so it drops to its own line instead of clipping, and the day row `flex-wrap` (seven 36×44 buttons always visible).
- Ingredients + Users: copy menu's pattern — header row `max-sm:flex-wrap` (title `max-sm:basis-full`), filter group `max-sm:w-full`, SearchBar `max-sm:w-auto max-sm:min-w-0 max-sm:flex-1`.
- Tests: Settings at 375×812, 744×1133, 800×1280, 1024×768 — no sideways scroll; all 7 `[aria-pressed]` day buttons inside the viewport, toggle "Su" then Save changes → `Setting open_days` includes 7; logo "Replace" buttons inside the viewport; nav scroller has active cue at 375/744 and clicking "Appearance" shows that section. Ingredients/Users at 375×812: "Add ingredient" / "Add user", "Filter by category" / "Filter by role" fully inside the viewport and open. 1440: settings nav is a 260 px column left of the form (bounding-box check).
- Commit `fix(tablet): settings, ingredients and users controls no longer clipped`.

### Final check (after Task 3, no commit unless a fix is needed)
- `php -d memory_limit=2G vendor/bin/pest tests/Browser/TabletAdminTest.php tests/Browser/TabletKitchenTest.php tests/Browser/TabletPosTest.php tests/Browser/ResponsiveTest.php tests/Browser/RowOpenTest.php tests/Browser/Fidelity` — all green, no new fidelity masks; then the feature suite once.
