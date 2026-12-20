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

### Task 3: Order summary — paid lines, Paid label, nothing-to-pay state (reviewed)
User bug 2026-12-21 (staging bill #5276, T2): order 1 served and paid (Rp 44.000), order 2 a QR order still `waiting`. The summary showed Total Rp 44.000, the row read "Served", and **Pay bill** opened a Payment dialog with no rows and "Pay Rp 0".
**Files:** `resources/js/components/pos/order-summary.tsx` (ordered quote ~:53 and row lock ~:87), `resources/js/pages/pos/index.tsx` (Pay bill → PaymentDialog), `resources/js/components/pos/payment-dialog.tsx` (guard), browser test in `tests/Browser/BillModeTest.php` (or a new `PaidLinesTest.php`).
- The ordered-lines quote counts only lines that are unpaid (`!l.paid && !l.payment_id`) and on a payable order (status in pending|cooking|ready|served|picked_up, or a cashier takeaway `waiting`) — the same set the Payment dialog pays. Paid lines still list, muted, with a `Paid` badge.
- Row lock label precedence: `Paid` before `Served` (a paid line always reads Paid; "Split equally" stays first).
- When the bill has nothing payable: **Pay bill** disabled, with caption "Nothing to pay yet" and, when the bill has a QR order in `waiting`, "Accept the new QR order first (Incoming)". PaymentDialog never opens with zero rows (return null / close if `lines.length === 0`).
- Test: bill with a paid served order + a waiting QR order → summary total shows only unpaid payable lines (Rp 0), row shows "Paid", Pay bill disabled with the Incoming caption; accept the QR order → total updates and Pay works for that line only.
- Commit `fix(pos): summary ignores paid lines; no Rp 0 payment`.

### Task 4: Add items to a held (unpaid) takeaway (reviewed)
User decision 2026-12-21: a held takeaway that is not paid can take more items, like a dine-in open bill; a paid takeaway stays closed.
**Files:** `resources/js/pages/pos/index.tsx` (~:154 `if (bill?.type === 'takeaway') return;` and the summary's "paid as it is" copy), `app/Services/OrderService.php` / `OrderController` (place an order onto an existing open takeaway bill: request `bill_id` for a held cashier takeaway; server checks the bill is open, type takeaway, unpaid, cashier source), tests `tests/Feature/` (OrderTest or TakeawayTest) + browser (`tests/Browser/TakeawayFlowTest.php`).
- Loading a held takeaway enters bill mode: new items go to the cart, "Already ordered" shows the held items, **Send** adds them as a new order on the same bill (held, not sent to the kitchen — same rule as the held takeaway: the kitchen gets it at payment), **Pay** pays everything.
- Server refuses adding to a paid/closed takeaway or a dine-in bill via `bill_id` (dine-in keeps using `table_id`) with 422 "This takeaway is already paid. Start a new takeaway." 
- Menu cards are never "dead": with a paid takeaway loaded (if that state exists) cards show disabled with that reason.
- Tests: hold takeaway (1 item) → load → add 2nd item → Send → bill has 2 orders, one payment pays both, the kitchen gets both at payment; adding to a paid takeaway → 422.
- Commit `feat(pos): add items to a held takeaway`.

### Task 5: Sidebar toggle as a visible half-circle tab (reviewed)
User request 2026-12-21: no hover-only toggle; a half-circle that sticks out of the sidebar edge, always visible.
**Files:** `resources/js/components/app-sidebar.tsx` (~:53-56 hover trigger), `resources/js/components/app-logo.tsx` (drop the `swap` hover behaviour), `resources/js/components/ui/sidebar.tsx` only if needed for overflow, tests (`tests/Browser/ShellTest.php` or Responsive) + Shell/Access fidelity.
- A 24×48 px half-circle tab (rounded on the outer side) on the sidebar's right edge, vertically aligned with the logo row, sticking out ~12 px; chevron `‹` when expanded, `›` when collapsed; `aria-label="Collapse sidebar"` / `"Expand sidebar"`; keyboard focusable; hit area ≥40 px (invisible padding); not shown on phones (<768, the sheet has its own close).
- The logo no longer swaps to the trigger on hover.
- 1440 fidelity: the tab is a new element on every screen — hide only it in the fidelity harness (one shared place, e.g. a `data-fidelity-hide` attribute the Fidelity helper hides) with reason "Sidebar toggle tab"; no masks.
- Test: tab visible without hover at 1440 and 1024, toggles collapsed/expanded, focusable via keyboard.
- Commit `feat(shell): always-visible sidebar toggle tab`.
