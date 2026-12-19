# R5 · Takeaway items in a dine-in bill + QRIS refund choice Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** A dine-in line can be marked **Takeaway** (packed to go, no service charge, still on the table's bill), shown on the KDS, kitchen ticket and receipt (#7); and refunding a QRIS-paid takeaway offers **Transfer** or **Cash** (cash comes out of the drawer).

**Architecture:** One additive column `order_lines.takeaway`. Service exemption lives in the two mirrored quote functions (`BillMath::quote` server, `lib/money.ts quote` client): each line may carry `takeaway`, and service is charged only on the non-takeaway share of the amount after discounts. A new `POST orders/{order}/takeaway` toggles lines that are not served and not paid. Refunds get `payments.refund_cash` (bool) that drives the drawer math.

**Tech Stack:** Laravel 12 + Inertia React/TS, Pest 4 (+ browser), Reverb/Echo.

**Spec:** docs/superpowers/specs/2026-12-18-revisi-mentor-design.md (R5) + user decisions 2026-12-19: **no packaging fee; no service charge on takeaway lines; tax as normal; QRIS refund = choice of transfer or cash at refund time.**

## Global Constraints
- Branch `rev/r5-takeaway-items` from `development`. No AI attribution lines in commits. Do not push.
- UI copy English, exactly as quoted. The label is **Takeaway** / **TAKEAWAY** — never "Bungkus".
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests.
- Money only through `PaymentService`; client and server quotes must give identical numbers for the same input.
- Fidelity ≤ 1%; intended layout changes get tight masks / hide only new elements, with reason. Never raise the limit.
- Migrations additive; never migrate:fresh/refresh/reset, db:wipe, db:seed on the dev DB.
- Keyboard works, accessible names, reduced motion respected.
- Since R1–R4: `/pos` without a shift auto-opens Start shift; bill mode in Order Summary (drawer → card → Pay bill; `startPayment(billId)`); QRIS method exists; split by item only (legacy equal finish-only).

## Review Focus
1. Client and server service amounts must match to the rupiah for mixed bills, with item and bill discounts, rounding, and split-by-item shares. Pinned in Task 1.
2. A paid line's takeaway flag must never change (its stored payment service would disagree). Pinned in Task 2.
3. A bundle must be marked as a whole (all its lines), never half. Pinned in Task 2/3.
4. A QRIS refund marked Cash must lower expected drawer cash exactly once and leave the shift's QRIS net unchanged; a Transfer refund must leave expected cash unchanged and lower the QRIS net. Pinned in Task 4.
5. A cash-paid takeaway refund keeps today's behaviour (no choice shown, from the drawer). Pinned in Task 4.

---

### Task 1: Service-exempt lines in the quote (server + client) (reviewed)
**Files:** `app/Services/BillMath.php` (`quote` :31-42), `resources/js/lib/money.ts` (`quote` :34-43), `app/Services/PaymentService.php` (where it builds quote lines :70-80, private `quote` :241-245, `payShare` allocation :182-188 keeps working), tests `tests/Unit/BillMathTest.php` (or the existing BillMath test), a JS-vs-PHP parity check (Feature test that runs the same fixtures through `BillMath::quote` and compares with expected numbers also asserted in a browser/vitest-free JS check — if the repo has no JS unit runner, assert the client numbers through a browser test on the payment dialog).

**Interfaces — Produces:**
- PHP: each `$lines` entry may include `'takeaway' => bool` (default false). `quote()` signature unchanged.
- TS: `quote(lines: { amount: number; discount: number; takeaway?: boolean }[], bill, rates)` unchanged otherwise.

- Rule (both sides, integer rupiah, same rounding as today):
  - `subtotal = Σ(amount − discount)`; `after = subtotal − billDiscount` (as today).
  - `dineSub = Σ(amount − discount)` over lines with `takeaway = false`.
  - `serviceBase = subtotal > 0 ? intdiv(after * dineSub, subtotal) : 0` (bill discount spread pro rata).
  - `service = intdiv(serviceBase * serviceRate, 100)`; tax and rounding unchanged (`tax = intdiv((after + service) * taxRate, 100)`).
  - All lines non-takeaway → identical to today's numbers.
- Pass `takeaway` from order lines wherever quote lines are built (PaymentService pay/split/payShare; POS order-summary, payment-dialog, split-dialog). Lines without the field behave as before.
- Tests: fixtures — (a) all dine-in (unchanged totals vs before), (b) 50.000 dine + 30.000 takeaway, service 5%, tax 10% → service 2.500, tax 8.250, (c) same with a 10% bill discount → serviceBase = intdiv(72.000×50.000, 80.000)=45.000 → service 2.250, (d) only takeaway → service 0. Same fixtures asserted for the TS `quote` (browser test reading the payment dialog numbers, or a tiny node script run in the test if one exists).
- **Setting (user decision 2026-12-19, not hard-coded):** `service_on_takeaway` (bool, default false) in Settings next to the service rate — Switch "Charge service on takeaway items", hint "Off: takeaway items in a dine-in bill have no service charge." ON → every line is charged service (today's numbers). Client receives it via `rates`.
- Commit `feat(money): no service charge on takeaway lines`.

### Task 2: Takeaway flag on lines + toggle endpoint + KDS/ticket/receipt (reviewed)
**Files:** migration `add_takeaway_to_order_lines` (`boolean takeaway default false`), `app/Models/OrderLine.php` (cast), `app/Services/OrderService.php` (`place` rules :41-66, `priceLine` :380-413, `expandBundles` :345-368, new `setTakeaway`), `app/Http/Controllers/OrderController.php` + route `POST orders/{order}/takeaway` (`can:pos.order`), `KitchenController` (:35), `OrderController::ticket` (:54), `ReceiptController` (:50-55), `PosController::card` (:114), `app/Events/OrderUpdated.php` payload lines; front: `components/maple/kitchen-ticket.tsx`, `lib/escpos.ts` (ticket :108-112, receipt ~:73-85), `components/maple/receipt-paper.tsx` (:74-83), `types/pos.ts` (`OrderCardLine`); tests feature + one browser (KDS shows TAKEAWAY).

**Interfaces — Produces:**
- `place()` accepts `lines.*.takeaway` and `bundles.*.takeaway` (nullable boolean); stored on each line (a bundle's flag copied to all its unit lines). Only meaningful for dine-in; for a takeaway bill ignore (store false).
- `OrderService::setTakeaway(Order $order, array $lineIds, bool $on, User $by): void` — locks the lines; refuses (422 "This item can't change any more.") if the order status is `served`/`picked_up`/`voided`/`rejected`, or any line is paid (`payment_id` set) or voided; a line in a bundle group expands to the whole group; then `OrderUpdated::send($order)`; audit `order.takeaway`.
- Route body `{ line_ids: int[], takeaway: bool }`.
- Display: KDS line badge **TAKEAWAY**; kitchen ticket prints a line `TAKEAWAY` under the item (bold); receipt shows `(Takeaway)` after the item name; bundles show it once on the bundle header.
- Tests: place with takeaway lines (dine-in) stores flags; bundle flag on all units; setTakeaway on pending ok and broadcasts; on served → 422; on a paid line → 422; ticket/KDS/receipt payloads include `takeaway`; the paid amount for a mixed bill matches Task 1's rule.
- Commit `feat(orders): takeaway lines on dine-in bills`.

### Task 3: POS — mark lines as Takeaway (reviewed)
**Files:** `components/item-sheet.tsx` (`CartLine` :15), `lib/bundles.ts` (`orderPayload` :78-84), `components/pos/order-summary.tsx` (cart lines :165-190, bill-mode Already ordered :150-161, totals :49, service row :199), `pages/pos/index.tsx` (new line :152), `payment-dialog.tsx`/`split-dialog.tsx` quote inputs; tests browser `tests/Browser/TakeawayItemsTest.php`, POS fidelity.

- `CartLine` gets `takeaway?: boolean`; `orderPayload` sends it for lines and bundles.
- Dine-in only (new order or bill mode): under each cart line a small toggle **Takeaway** (`role="switch"` or a checkbox, accessible name "Takeaway {name}"); in bill mode each "Already ordered" row that is not served and not paid shows the same toggle (calls the Task 2 endpoint; disabled with tooltip "Served" / "Paid" otherwise).
- **Takeaway all** button above the lists (dine-in): toggles every eligible line (cart + already ordered) on; if all eligible are already on, toggles them off. Label switches to **Dine in all** when all are on.
- Totals/service in the summary and dialogs use Task 1's quote with each line's flag, so the Service row shrinks accordingly.
- Takeaway bills: no toggles.
- Tests: add 2 items to a new dine-in order, mark one Takeaway → Service row equals 5% of the other only; send → KDS shows TAKEAWAY on that line; bill mode: toggle an ordered pending line → KDS updates (reload) and Pay bill total changes; served line toggle disabled; Takeaway all marks all unserved; a bundle toggles as one.
- Fidelity: `pos-order-at-cashier` (takeaway cart — no toggles) unchanged; dine-in screens: tight masks/hide with reason "R5 #7".
- Commit `feat(pos): mark dine-in items as takeaway`.

### Task 4: QRIS refund — Transfer or Cash (reviewed)
**Files:** migration `add_refund_cash_to_payments` (`boolean refund_cash nullable`), `app/Services/PaymentService.php` (`cancelTakeaway` :304-340), `app/Http/Controllers/PaymentController.php` (`refund` :58-73), `app/Services/ShiftService.php` (`cashTotals` :63-70, `qrisSales` :73-78), `app/Http/Controllers/ReceiptController.php` (:59-63), `OrderHistoryController` (refund action payload), `resources/js/pages/receipts/show.tsx` (`CancelDialog` :69-95), `resources/js/pages/orders/index.tsx` (`CancelDialog` use :259-260); tests feature + browser.

- `cancelTakeaway(Payment $p, string $reason, User $by, User $approver, bool $cash = true)`: sets `refund_cash = $cash` for every refund (cash-paid payments always true). `refund_shift_id` stays the open shift (audit trail).
- `PaymentController::refund` validates `refund_method` `nullable|in:cash,transfer`; required when the payment method is not cash; cash-paid payments ignore it (always cash).
- `ShiftService::cashTotals.refunds` = payments refunded in this shift with `refund_cash = true` (any method). `qrisSales` = QRIS sales of the shift − QRIS payments refunded in this shift with `refund_cash = false` (a QRIS refunded in cash moved money out of the drawer instead). Expected cash = opening + cash sales − cash refunds.
- Cancel dialog: when the payment method is QRIS, a required choice **"Pay back by"**: **Transfer** / **Cash from the drawer** (radio or SegmentedToggle), hint for Transfer "Send the money back to the guest's account."; cash-paid shows no choice (today's dialog).
- Receipt page and order history pass the payment method to the dialog.
- Tests: cash-paid refund unchanged (expected cash drops); QRIS refund Transfer → expected cash unchanged, QRIS net drops; QRIS refund Cash → expected cash drops by the total, QRIS net unchanged; missing choice for QRIS → 422; browser: QRIS receipt → Cancel → choose Cash → refunded.
- Commit `feat(payments): QRIS refunds by transfer or cash`.

### Task 5: Guest QR page — whole card, Takeaway from the phone, "My orders", ordered-by (reviewed)
User decisions 2026-12-19 (mentor's concern: a table bill shown to guests reads like proof that every line belongs to the table, although anyone scanning the table QR can add orders).

**Files:** `resources/js/pages/guest/menu.tsx` (cards ~:88-103, cart, `My table's bill` :109), `resources/js/pages/guest/status.tsx` (`My table's bill` :92), the guest cart/checkout component, `app/Http/Controllers/Guest/GuestOrderController.php` (bill view ~:117, store), migration `add_ordered_by_to_orders` (`string ordered_by nullable`, `string device_id nullable`), `app/Services/OrderService.php` (`place` stores `ordered_by` = the typed guest name for QR orders, cashier's name for POS orders; `device_id` from a guest cookie/local id for QR), `PosController::card` (+ `ordered_by`, `source`, `created_at` time), `resources/js/components/pos/order-summary.tsx` bill-mode "Already ordered" grouped by order with a caption; tests feature + browser.

- **Whole card adds** on the guest menu, same behaviour as POS #2: tap anywhere on the card → add (items with options open the pick sheet); sold-out/closed cards don't react; the Add button stays as the visual cue and keyboard control (its click bubbles; no double add).
- **Takeaway from the phone** (dine-in table QR only): each guest cart line has the same **Takeaway** toggle as the POS (Task 3), sent as `lines.*.takeaway` / `bundles.*.takeaway`; no service charge on those lines (Task 1). Not shown for a takeaway QR order.
- **"My orders" replaces "My table's bill"** on `menu.tsx` and `status.tsx` — **not a button: an inline summary section shown directly on the page** (user decision). It lists only the orders placed from this phone (by `device_id`) at this table today: each order's time, status chip, its lines (qty × name, Takeaway marker) and the order amount, plus "Your total" of this phone's orders. No table total, no other guests' orders. Hidden when this phone has no orders yet. Remove the "My table's bill" buttons/sheet and the table-bill endpoint/props from the guest side if nothing else uses them.
- **Ordered by (cashier only):** in POS bill mode, "Already ordered" groups lines per order with a caption "Order {k} · {ordered_by} · {HH:MM} · {Cashier|QR}". Not shown to guests.
- Hand-over of takeaway packages before payment is an outlet SOP, not a feature (user decision).
- Tests: guest card tap adds one line (qty 1) and a sold-out card adds none; guest marks a line Takeaway → stored flag + service excludes it; "My orders" shows only this phone's orders (a second phone's order at the same table is not listed) and no "My table's bill" button exists; POS bill mode shows "Order 2 · Andi · … · QR" for a QR order.
- Commit `feat(guest): whole-card add, takeaway from the phone, my orders, ordered-by`.

### Task 6: Pending lines editable in bill mode + menu card hover (reviewed)
User decision 2026-12-19.

**Files:** `app/Services/OrderService.php` (`voidLines` :189-, line lock :204 — reuse), `app/Http/Controllers/OrderController.php` (void route already `orders/{order}/void`, `can:pos.void_before_kitchen`), `resources/js/components/pos/order-summary.tsx` (bill-mode Already ordered rows), `resources/js/components/pos/menu-grid.tsx`, `resources/js/pages/guest/menu.tsx` (cards); tests feature + browser.

- Bill mode, rows whose order is **pending** (accepted, kitchen not started) and line not paid/voided: a **−** button (reduce qty by 1) and a **remove** icon button (`aria-label="Remove {name}"`). Both go through the existing void-before-kitchen path (partial qty supported if the service supports it; otherwise add a `qty` to void one unit — keep stock restore exact). Reason defaults to "Guest changed mind" without a dialog. Bundles: remove the whole bundle only (no −).
- Rows that are cooking/ready/served or paid: no −/remove (existing Void flow with approval stays in the drawer).
- **Race safety (user concern):** the server re-checks status inside the existing row lock; if the order is no longer pending → 422 "The kitchen just started this item. Ask for a void instead." The UI changes only after the server succeeds (no optimistic removal) and shows that message as a toast. A repeated remove of an already-voided line is a no-op (stock restored once). OrderUpdated broadcasts so the KDS updates.
- **Hover animation** on menu cards (POS menu-grid and guest QR menu): `hover:-translate-y-0.5 hover:shadow-e2 transition-[transform,box-shadow] duration-150 motion-reduce:transition-none motion-reduce:hover:translate-y-0`; none on sold-out/closed cards.
- Tests: remove a pending line → voided, stock restored, KDS payload without it; − on qty 2 → qty 1 (or one unit voided) and stock restored for one; status flipped to cooking right before remove → 422 with the message and stock unchanged; double remove → stock restored once; cooking row shows no −/remove; browser: hover keeps layout (fidelity unchanged).
- Commit `feat(pos): edit pending items in bill mode; menu card hover`.

### Task 7: One Rp / % discount toggle for the whole payment dialog
User decision 2026-12-19 (replaces R2 #16's per-field toggle).

**Files:** `resources/js/components/pos/payment-dialog.tsx` (discount `Cell`, Discount column header, bill discount row), tests `tests/Browser/DiscountToggleTest.php`, POS fidelity `pos-payment-with-discount` mask.

- One `SegmentedToggle size="sm"` (`Rp | %`, `aria-label="Discount type"`) in the **Discount** column header; default Rp. The mode applies to every discount field (per item and whole bill).
- Remove the toggle from inside each `Cell`; cells become plain inputs again (keep digits-only, thousands dots in Rp mode, 1–100 + "Max 100%" with aria-describedby in % mode).
- Switching the mode clears every discount field.
- Server unchanged (`{type, value}` per field, all fields share the type).
- Tests: switch to % → 10 on a Rp 50.000 line shows −Rp 5.000 and the bill field also reads as %; switching back clears all fields; 150 in % → "Max 100%" and Pay disabled; saved payment records percent for line and bill discounts.
- Fidelity: tighten/adjust the "R2 #16" masks to the new header toggle (smaller footprint), reason "R5: one discount toggle".
- Commit `feat(pos): one Rp/% toggle for all discounts`.
