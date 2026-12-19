# R6 stage 2 · Cashier on a tablet Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** The POS works comfortably on cashier tablets: iPad mini / 8" Android portrait (744–800 px), and 1024 landscape.

**Architecture:** Tablet range = **744 px and up** (user decision). Use an arbitrary breakpoint `min-[744px]:` / `max-[1023px]:` scoped to POS components; do not change the global `md`/`lg` breakpoints. POS page goes **side by side from 744** (user choice A): menu grid left, Order Summary right (sticky, full height). Desktop ≥1280 must render exactly as today (desktop fidelity green, no new masks).

**Tech Stack:** Inertia React/TS, Tailwind v4, Pest 4 browser.

**Spec:** R6 spec + audit docs/superpowers/plans/2026-12-19-r6-cashier-audit.md + user decisions 2026-12-19 (tablet ≥744; layout A side by side; "apply the audit's best recommendations").

## Global Constraints
- Branch `rev/r6-mobile-cashier` from `development`. No AI attribution lines in commits. Do not push.
- ≥1280 (fidelity viewport 1440) unchanged: full tests/Browser/Fidelity green, no new masks. 1024 may change only where the audit says (touch targets, menu density).
- Touch targets ≥ 40×40 px on POS screens at 744–1279.
- No sideways scroll; dialogs keep ≥16 px side margin.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests. Docker + `docker compose up -d db`.
- Keyboard + accessible names unchanged; reduced motion respected.

## Review Focus
1. Side-by-side at 744 must leave the menu ≥ 2 cards per row and the summary fully usable (buttons reachable without page scroll).
2. Bill mode at every tablet width shows the loaded bill without scrolling.
3. 1024 landscape: menu ≥ 2 cards, summary sticky, nothing cut.
4. Desktop (1440) identical.
5. Long item names / many cart lines scroll inside the summary, not the page.

---

### Task 1: POS side by side from 744 + sidebar + toolbar (reviewed)
**Files:** `resources/js/pages/pos/index.tsx` (layout ~l.160, toolbar), `resources/js/components/pos/order-summary.tsx` (~l.128 width/sticky), `resources/js/components/pos/menu-grid.tsx` (card width), app sidebar component (rail at 744–1023 on /pos); tests `tests/Browser/TabletPosTest.php`.
- From 744: `min-[744px]:flex-row`; Order Summary `min-[744px]:sticky min-[744px]:top-… min-[744px]:h-[calc(100dvh-…)] min-[744px]:w-[320px] lg:w-[380px]` (keep today's ≥lg width) with its own internal scroll for lines; menu grid fills the rest.
- Menu cards: below lg allow a compact card (min ~156 px) so ≥ 2 per row at 744 and 800; ≥ lg keep today's 182 px card.
- Sidebar: on /pos between 744 and 1279 collapse the rail to icons-only or hide behind the hamburger so the menu keeps ≥ 2 cards (choose the smaller change consistent with the app shell; ≥1280 unchanged).
- Toolbar: Open bills / Ready / Incoming stay on one row; count badges overlay the buttons (no orphaned badge).
- Bill mode: when a bill is loaded, the summary is visible (side by side now); additionally `scrollIntoView` the summary on narrower-than-744 (phone) layouts.
- Tests at 744×1133, 800×1280, 1024×768: summary and menu side by side (both bounding boxes in viewport, summary right of menu), ≥2 cards per row, after Add the line is visible without page scroll, Send/Pay buttons within viewport; bill mode shows "Already ordered" in viewport after tapping a card.
- Commit `feat(tablet): POS side by side from 744px`.

### Task 2: Dialogs and sheets keep a margin (reviewed)
**Files:** `resources/js/components/pos/pos-panel.tsx` (PosDialog/PosSheet inline maxWidth), `payment-dialog.tsx`, `split-dialog.tsx`.
- Replace inline `maxWidth: N` with `max-w-[min(Npx,calc(100%-2rem))]` (same N) so dialogs keep 16 px margins at 744; desktop widths unchanged.
- Tests at 744: payment and split dialog left/right ≥ 16 px from the viewport edge; fidelity unchanged.
- Commit `fix(tablet): POS dialogs keep a margin on tablets`.

### Task 3: Tablet touch targets on POS (reviewed)
**Files:** `components/maple/quantity-stepper.tsx`, `components/pos/menu-grid.tsx` (Favourite heart, search), `pages/pos/index.tsx` toolbar buttons, `components/pos/incoming-orders.tsx` (tabs, Reject/Accept), `components/pos/ready-to-serve.tsx` (tabs, Mark as served), `components/pos/open-bills.tsx` (Orders-on expander), `pos-panel.tsx` close buttons, `payment-dialog.tsx` (Rp/% toggle, discount inputs, quick-cash chips), `split-dialog.tsx` (guest/assign circles), `components/maple/clock-in-dialog.tsx` (chips, Close), `receipts/show.tsx` (Back/Print).
- All the above ≥ 40×40 at `max-[1279px]:` (tablet + small laptop POS), ≥1280 unchanged.
- Test: at 800×1280 and 1024×768 on POS states (cart, Incoming, Ready, Open bills, Payment, Split, Start shift) every visible button/tab/input in the main surfaces is ≥ 40 px tall (reuse the stage-1 helper; include the summary and dialogs).
- Commit `feat(tablet): 40px touch targets on the POS`.
