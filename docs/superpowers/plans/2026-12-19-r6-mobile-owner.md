# R6 stage 1 · Owner on a phone Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** An Owner can use Dashboard, Insights, Sales, Orders, Shifts, Stock history, Attendance, Customers, the bell, stock opname review and goods receipts comfortably on a 375×812 phone.

**Architecture:** Mobile-only Tailwind classes (`max-md:` / default + `md:` overrides) on existing pages and shared components; no new routes or server changes. Three Owner-critical wide tables get a **card list below `md`** (opname review lines, goods-receipt lines, shifts); other wide tables keep their own horizontal scroller plus an edge-fade cue. Desktop/laptop rendering must not change (fidelity suite unchanged).

**Tech Stack:** Inertia React/TS, Tailwind v4, Pest 4 browser.

**Spec:** docs/superpowers/specs/2026-12-18-revisi-mentor-design.md (R6) + audit docs/superpowers/plans/2026-12-19-r6-owner-audit.md + user decision 2026-12-19 (cards for the 3 critical tables, scroll + cue for the rest; cashiers mostly on tablets → stage 2).

## Global Constraints
- Branch `rev/r6-mobile-owner` from `development`. No AI attribution lines in commits. Do not push.
- Only `< md` (768px) behaviour changes; ≥ md must render exactly as today — the whole `tests/Browser/Fidelity` suite (desktop) stays green with no new masks.
- Touch targets on phones ≥ 40×40 px for buttons, tabs, icon buttons, selects (min-h-10 / size-10 below md).
- No page scrolls sideways at 375px; no element's right edge beyond the viewport (except inside an intended horizontal scroller).
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests. Docker Desktop + `docker compose up -d db` running.
- Keyboard + accessible names unchanged; reduced motion respected.
- Since R1–R5: `/pos` without a shift auto-opens Start shift; `TableRow onOpen`; bill mode; etc.

## Review Focus
1. Any desktop regression (fidelity must stay green without new masks).
2. Card lists must show the same data as the table (no hidden column dropped) and keep row actions (row onOpen, reasons select on opname review).
3. Sticky approve bar on opname review must not cover the last card (bottom padding).
4. Long names/numbers in cards wrap instead of overflowing.
5. Real data volumes (many rows, long supplier names) — test with seeded extra rows where cheap.

---

### Task 1: Phone touch targets + tab-row scroll cue (reviewed)
**Files:** `resources/js/components/ui/button.tsx`, the shared pill/segmented tabs (`components/ui/tabs.tsx` pill variant), icon buttons (`components/ui/icon-button.tsx` or equivalent), `components/ui/select.tsx` trigger; pages using small link-buttons flagged in the audit (insights "Open Goods Receipt", notifications "Mark all read", sales "By quantity/By revenue"); tab rows in `pages/orders/index.tsx`, `pages/reports/attendance.tsx`, `pages/stock-opname/index.tsx`, `pages/stock/history.tsx`, `pages/customers/index.tsx`.
- Below md: Button sizes sm/md get `max-md:min-h-10`; pill tabs `max-md:h-10`; icon buttons `max-md:size-10`; select trigger `max-md:min-h-10`. ≥ md unchanged.
- Horizontal tab rows: keep the scroller; add a right-edge fade (mask-image gradient) only when content overflows (simple: always on the scroller below md, `md:mask-none`).
- Test: extend `tests/Browser/ResponsiveTest.php` with an Owner phone pass (375×812) over the audited pages asserting no sideways scroll and that every visible `button, [role=tab], a[class*=button]` in the main content is ≥ 40px tall (helper script).
- Commit `feat(mobile): phone-sized touch targets and tab scroll cue`.

### Task 2: Stock opname review on a phone (reviewed)
**Files:** `resources/js/pages/stock-opname/review.tsx`; test in ResponsiveTest (or new `tests/Browser/MobileOwnerTest.php`).
- Header: below md, title/metadata full width; actions (Reject/recount, Approve and post) move to a **sticky bottom bar** (full-width buttons, safe-area padding); page gets bottom padding so the last card isn't covered.
- Lines: below md, the table is replaced by a **card list** (md:hidden / max-md:hidden pair): ingredient + unit; "System {x} → Counted {y}"; Difference (coloured, as table); "Left empty" badge; reason select (same component/value as the table row, full width, ≥40px); note.
- Summary ("{a} counted, {b} left empty") visible above the cards.
- Test: at 375 the Approve button is within the viewport, a card shows System/Counted/Difference for a line with a difference, picking a reason in the card and approving posts (reuse an opname fixture from OpnameTest).
- Commit `feat(mobile): stock opname review fits a phone`.

### Task 3: Goods receipts on a phone (reviewed)
**Files:** `resources/js/pages/goods-receipts/index.tsx` (filter row ~l.147, supplier select ~l.158, wrapper ~l.185), `resources/js/pages/goods-receipts/edit.tsx` (read-only view lines table); test.
- List: add `min-w-0` to the flex card; filters `flex-wrap` (supplier select full width below md); table wrapper `overflow-x-auto` (not hidden) + edge cue; rows keep onOpen.
- Read-only receipt view: below md, lines as **cards** (ingredient, purchase unit, qty × price, line total). The editable form keeps its table (input table; out of scope for Owner phone — note in report).
- Test: at 375 the list card's right edge ≤ viewport, supplier filter visible, a long supplier name wraps; a posted receipt's lines show qty and total on a card.
- Commit `feat(mobile): goods receipts list and view on a phone`.

### Task 4: Attendance, Shifts, Dashboard on a phone (reviewed)
**Files:** `resources/js/pages/reports/attendance.tsx`, `resources/js/pages/shifts/index.tsx`, `resources/js/pages/dashboard.tsx` (~l.188 Sales by hour, Today's Overview mini-chart empty state).
- Attendance: header stacks below md (subtitle full width under actions); week arrows ≥ 40px; stat card caption not cut (wrap); week tab row uses the Task 1 cue.
- Shifts: below md a **card list** per shift: cashier, date, opened–closed, opening cash, expected, counted, **difference** (coloured), QRIS (if > 0); same row open action.
- Dashboard: Sales-by-hour x-axis shows every 4th hour label below md (or `interval` computed from width); empty-state text gets its own row (no overlap with the baseline).
- Test: attendance header subtitle wraps to ≤ 3 lines at 375; a shift card shows its difference; dashboard hour labels don't overlap (assert visible tick count ≤ 7 at 375).
- Commit `feat(mobile): attendance, shifts and dashboard on a phone`.
