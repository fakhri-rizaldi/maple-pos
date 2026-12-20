# POS order summary drawer on small screens Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Below 1024 the POS menu gets the full width and the Order Summary opens from a bottom bar (drawer from the right at 744–1023, bottom sheet below 744); 1024–1279 keeps a narrower side panel; ≥1280 unchanged. Menu cards show a quantity badge and a tap pulse.

**Architecture:** Client only. `pages/pos/index.tsx` renders the existing `OrderSummary` either inline (≥1024) or inside a shadcn `Sheet` (side `right` at 744–1023, `bottom` below 744) driven by one `orderOpen` state; a new `components/pos/order-bar.tsx` shows the counts. Width switch via a `useSyncExternalStore` matchMedia hook like `hooks/use-compact.ts` (one mounted `OrderSummary` only).

**Tech:** Inertia React/TS, Tailwind v4, shadcn Sheet, Pest 4 browser.

**Spec:** docs/superpowers/specs/2026-12-21-pos-order-drawer-design.md

## Global Constraints
- Branch `feat/pos-order-drawer` from `development`. No AI attribution lines in commits. Do not push.
- ≥1280 unchanged: 1440 fidelity green, no new masks. Touch ≥40 px below 1280 (`pos-touch`); no sideways scroll at 375/744/800/1024.
- No change to ordering/payment/money logic or server code. Exactly one `OrderSummary` mounted at a time.
- UI copy English: bar text `{n} items · {Rp total}` with button `View order`; singular `1 item`.
- Tests serial `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`; `npx vite build` before browser tests; never migrate:fresh/refresh/reset, db:wipe, db:seed.

## Review Focus
1. Bill mode on <1024: loading an open bill / held takeaway opens the drawer; paying, splitting, voiding, waste, bill −/remove all still reachable inside it.
2. Drawer state vs live polling: a poll/Echo reload must not close the drawer or lose the cart; Send/Pay success closes it and the bar hides when empty.
3. The bar never covers the last menu row or the shift banner; the pick sheet (ItemSheet/BundleSheet) and dialogs (payment, split, QRIS) still open above the drawer correctly.
4. Resizing/rotating across 1024 and 744 keeps the cart and does not mount two summaries.
5. 1024–1279 side panel at 340 px: summary contents (bill rows, totals, Pay/Send pinned) still fit without overflow.

---

### Task 1: Order bar + drawer/sheet below 1024 (reviewed)
**Files:** `resources/js/pages/pos/index.tsx` (layout around :186-202; remove the <744 `scrollIntoView` effect), new `resources/js/components/pos/order-bar.tsx`, new hook `resources/js/hooks/use-wide.ts` (`useWide(): boolean` = `(min-width: 1024px)`, server snapshot `true`), `resources/js/components/pos/order-summary.tsx` (aside width: 1024–1279 → `lg:w-[340px] xl:w-[380px]`; keep ≥1280 classes identical; when rendered in the sheet drop the sticky/height classes via a prop `inSheet?: boolean`), tests `tests/Browser/TabletPosTest.php` (+ new cases), adjust existing tablet/phone POS tests that expect the summary inline.
**Interfaces:** `OrderBar({ count, total, onOpen }: { count: number; total: number; onOpen: () => void })` — fixed bottom, `pos-touch`, `aria-label="Order"`, hidden when `count === 0 && total === 0`.
- `count` = cart qty + loaded bill's unpaid line qty; `total` = what the summary shows as total for cart + bill (reuse its quote; don't duplicate money math — lift the existing quote or read it from OrderSummary via a small exported helper).
- Sheet: side `right` (width `min(420px, 100vw-24px)`) at 744–1023, `bottom` (max-h 90dvh) below 744; title "Order summary" (sr-only ok). Opens on bar tap, on loading a bill/held takeaway, and when any summary action needs it; closes on Send/Pay success.
- Page bottom padding equals bar height while the bar shows.
- Tests at 375×812, 744×1133, 800×1280: tap a plain item → bar shows `1 item · Rp …`, summary NOT visible; tap `View order` → summary visible inside the sheet, Send works and closes it, bar hides. Load an open bill at 800 → drawer opens with the bill. At 1024×768 summary inline at 340 px, no bar. At 1440 no bar, layout unchanged (fidelity). Poll reload with drawer open keeps it open.
- Commit `feat(pos): order bar and drawer on small screens`.

### Task 2: Menu card quantity badge + tap pulse (reviewed)
**Files:** `resources/js/components/maple/menu-grid.tsx` (card), `resources/js/pages/pos/index.tsx` (pass `inCart: Record<itemId, qty>`), CSS keyframe in `resources/css/app.css` (`motion-safe` only), tests in `tests/Browser/TabletPosTest.php`.
- Badge `{qty}×` top-left over the photo for items in the new cart (bundles by bundle id); not shown for a loaded bill's ordered lines. Must not cover the promo badge (Menu discounts put a badge on the photo — place them so both are visible) or the favourite heart.
- Tap pulse: 150 ms scale 0.97 → 1 on add; none with `prefers-reduced-motion`.
- ≥1280: badge appears only when the cart has the item — fidelity seeds' carts are empty or must stay unchanged; if a fidelity screen has a cart with items, hide the badge there with reason "POS drawer: quantity badge" (no masks).
- Tests: tap a plain item twice → card shows `2×`; remove from summary → badge gone; reduced motion → no animation class.
- Commit `feat(pos): quantity badge and tap feedback on menu cards`.
