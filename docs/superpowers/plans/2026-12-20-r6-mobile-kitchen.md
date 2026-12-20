# R6 stage 3 · Kitchen on a tablet + no void after cooking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Kitchen (Dapur) screens work on tablets (744 px+), and an item that reached the kitchen can no longer be voided — a restaurant mistake is written off as waste instead.

**Spec:** R6 spec + audit docs/superpowers/plans/2026-12-20-r6-kitchen-audit.md + user decisions 2026-12-20:
- **No void from Cooking on** (cooking / ready / served / picked_up), not even with an Owner PIN.
- A **restaurant mistake** is handled by **"Waste: restaurant mistake"** — **no PIN**; reason required from a list; the item leaves the bill (guest doesn't pay); ingredients recorded as waste; Owner + Dapur notified; labelled so it can be told apart from ordinary waste.
- Before the kitchen (waiting / pending) Void stays as today.
- Tablet range 744 px+; ≥1280 unchanged (1440 fidelity green, no new masks).

## Global Constraints
- Branch `rev/r6-mobile-kitchen` from `development`. No AI attribution lines in commits. Do not push.
- Money/stock only through existing services (`OrderService::voidLines` / `voidLocked`, `StockLedger`); each line counted once; R5 `split_from_id` group math kept.
- Touch targets ≥ 40 px on kitchen surfaces below 1280; no sideways scroll; ≥1280 unchanged.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests. Docker + `docker compose up -d db`.
- UI copy English, exactly as quoted. Keyboard + accessible names; reduced motion.

## Review Focus
1. No API path can void a cooking+ line (cashier, Owner, PIN, crafted payload, bill mode −/remove, drawer).
2. Waste-mistake removes the line from what the guest pays (bill totals, split, QRIS) and from sales reports, but stock is never returned; a paid line can't be wasted.
3. Waste-mistake shows up distinctly in the waste/stock history and notifications.
4. KDS at 744/800 portrait shows Pending, Cooking and Ready without scrolling past whole screens.
5. Goods receipt draft lines and opname count inputs usable at 744/800/1024 (≥40 px, nothing off-screen).

---

### Task 1: No void after cooking; "Waste: restaurant mistake" (reviewed)
**Files:** `app/Services/OrderService.php` (`voidLines` ~:222-265, `voidLocked` ~:269-312, `announceVoid`), `app/Http/Controllers/OrderController.php` (void ~:86-100 → remove PIN path for after-kitchen; new `POST orders/{order}/waste-mistake`, `can:pos.order`), Parameters (a reason group for mistake reasons, seeded: "Wrong item cooked", "Dropped / damaged", "Quality issue"), `NotifyEvents` (reuse `item_voided_after_cooking` relabelled "Item wasted: restaurant mistake" or a new event — keep the matrix consistent), stock movement type/label (`waste_void` with a reference "Restaurant mistake · {reason}" — or a dedicated type if reports need it), POS UI: drawer order rows + bill mode rows (`open-bills.tsx`, `order-summary.tsx`): cooking+ lines show **"Waste: restaurant mistake"** (dialog: reason select required, confirm) instead of Void; tests feature + browser.
- Server: `voidLines` refuses any order not in waiting/pending with 422 "This item is already being cooked and can't be voided." (approver ignored). Remove/retire the after-kitchen approval branch and its UI (PIN fields).
- `OrderService::wasteMistake(Order $order, array $lineIds, string $reason, User $by): void` — same locks as voidLines; only cooking/ready/served/picked_up orders; refuses paid or voided lines (422); bundles whole; marks lines voided (so bills/totals/split exclude them) with `void_reason = "Restaurant mistake · {reason}"`; stock: `waste_void` movements (no return), reference/label "Restaurant mistake · {reason}"; audit `order.waste_mistake`; notify Owner + Dapur; OrderUpdated broadcast; closeIfDone.
- Reports: OrderHistory "waste" count and stock history show these as waste with the "Restaurant mistake" label.
- Tests: void on cooking → 422 even with an Owner PIN payload; void on pending unchanged; wasteMistake on cooking removes the line from the bill total and from a later payment, writes waste (stock not returned), notifies Owner and Dapur, audit written; on paid line → 422; on pending → 422 (use Void); bundle wasted whole; browser: bill mode cooking row shows "Waste: restaurant mistake", choose reason, confirm → line gone, total drops.
- Commit `feat(orders): no void after cooking; waste a restaurant mistake`.

### Task 2: Goods receipt form + opname count sheet on tablets (reviewed)
**Files:** `resources/js/pages/goods-receipts/edit.tsx` (draft line input table), `resources/js/pages/stock-opname/count.tsx` (count table, Note column, search), tests `tests/Browser/TabletKitchenTest.php`.
- Below lg (and below md for phones) draft receipt lines become **stacked line cards**: ingredient picker (full width), purchase unit, qty, price, line total, remove (40px); inputs ≥ 40 px; ≥ lg keeps the table (≥1280 unchanged).
- Opname count sheet below lg: cards per ingredient (System, Counted input ≥40 px, Difference, Note input ≥40 px); search ≥40 px; ≥ lg table unchanged.
- Tests at 744×1133, 800×1280, 1024×768: no element beyond the viewport, remove button and line total visible, inputs ≥40 px, adding a line and saving works; opname counted input + note usable and Difference updates.
- Commit `feat(tablet): goods receipt and opname count on tablets`.

### Task 3: Kitchen Display on tablets (reviewed)
**Files:** `resources/js/pages/kitchen/index.tsx`, `resources/js/components/maple/kitchen-ticket.tsx`, the sound banner.
- Portrait 744–1023: show the three status columns as **tabs/segmented control (Pending · Cooking · Ready with counts)** at the top, one column visible at a time, 2 tickets per row if they fit (min ticket width ~340); ≥1024 keep today's layout.
- Header controls (order-type tabs, Log waste, sound bell, account) ≥ 40 px below 1280 (apply `pos-touch` or equivalent to the kitchen page root).
- "Tap to enable sound" banner must not cover ticket actions: give the page bottom padding equal to the banner height while it shows (or move it to the header).
- Tests at 744×1133, 800×1280, 1024×768, 1280×800: each status reachable without scrolling past other columns (portrait via tabs), Start/Ready buttons within viewport and not covered by the banner, header targets ≥40 px; 1440 fidelity unchanged.
- Commit `feat(tablet): kitchen display on tablets`.
