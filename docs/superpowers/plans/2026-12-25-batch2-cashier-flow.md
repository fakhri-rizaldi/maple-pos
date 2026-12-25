# Revisions Batch 2 (Cashier Flow) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A simpler Order Summary (Dine in | Takeaway pill, no Hold, one Waste button), and split bills where each guest's receipt can be printed the moment they pay, under their own name.

**Architecture:**
- R3 is a front-end rework of `order-summary.tsx` plus a "pays later" exit in the payment dialog. The server already keeps an unpaid cashier takeaway as an open bill (`PosController` `open_bills` includes cashier takeaways in `waiting`), so no new state is needed.
- R8 prints receipts without leaving the POS: through a hidden iframe for one receipt, and a new page for all receipts of a bill.
- R9 adds one nullable column, `payments.guest_name`.

**Tech Stack:** Laravel 12, Inertia React/TS, Pest 4 (+ browser).

**Spec:** `docs/revisi/2026-12-25-revisi.md` (Batch 2: R3a–c, R8, R9).

## Global Constraints

- UI copy is English, exactly as quoted. Responsive at 375 / 744–800 / 1024 / 1440, and touch targets are ≥ 40px below 1280.
- Fidelity tests stay ≤ 1% with no new masks. A revised area the design does not draw is put back to the design markup, or hidden in its test, with a one-line reason. FigCraft is not changed.
- Tests run serially: `php -d memory_limit=2G vendor/bin/pest <paths>`. Run `npx vite build` before browser tests.
- No AI attribution in commits.
- A takeaway that is not paid is **not cooked**: its order stays `waiting` until payment, exactly as Hold behaved.

## Review Focus

- The cashier taps "Customer pays later", then comes back. Opening the bill from Open bills, adding an item and paying sends everything to the kitchen once, with one pickup number (Task 2 test).
- An equal split (shares) as well as a split by item: each guest's receipt prints and carries the name (Tasks 3–4 tests).
- A guest name with accents or emoji, up to 40 characters, prints without breaking the 58/80 mm layout (Task 4 test, 58 mm).
- The Waste dialog lists only lines the kitchen has started or served and nobody has paid. It is not shown when no such line exists (Task 1 test).
- A browser-mode print while the split dialog is open keeps the dialog and the remaining guests' assignments (Task 3 test).

---

### Task 1: Order type pill and one Waste button (R3a, R3c)

**Files:**
- Modify: `resources/js/components/pos/order-summary.tsx` (type card ~lines 140-160; ordered rows ~199-222; the "Takeaway all" row ~188)
- Create: `resources/js/components/pos/waste-pick-dialog.tsx` (pick lines, then hand them to the existing `VoidDialog`)
- Test: `tests/Browser/OrderSummaryFlowTest.php` (create)

**Interfaces:**
- Consumes: `VoidDialog` from `resources/js/components/pos/void-dialog.tsx` (props `order`, `lineIds`, `onClose`) and `IN_KITCHEN`.
- Produces: `WastePickDialog({ bill, onClose })`. It lists each order's unpaid rows whose order status is in `IN_KITCHEN` or `served` (the exact condition used per row today). Picking rows of one order opens `VoidDialog` for that order.

- [ ] **Step 1: Write the failing tests:**
  - `it('switches order type with a Dine in | Takeaway pill')` at 375, 800, 1440: the pill `role=radiogroup` named "Order type" exists, and "Dine in · at the cashier" and "Takeaway guests pay up front" are gone. Choosing Takeaway shows only one action button, "Pay now · Rp …".
  - `it('wastes a mistake from one button beside Takeaway all')`: open a bill with one cooking and one pending order. No per-row "Waste: restaurant mistake" button exists, and one button with that name sits right of "Takeaway all". Clicking it lists only the cooking order's rows; picking one opens the reason dialog, and confirming logs waste as today. A bill with no started order has no such button.
- [ ] **Step 2: Run** them. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Replace the type card with `SegmentedToggle` `aria-label="Order type"`, options `[{value:'dine_in',label:'Dine in'},{value:'takeaway',label:'Takeaway'}]`, the same component as the discount `Rp | %`.
  - The table/guest fields stay below it.
  - Remove the per-row waste button. Add one outline button "Waste: restaurant mistake" in the "Takeaway all" row (alone on takeaway bills) that opens `WastePickDialog`.
- [ ] **Step 4: Fidelity:** in `PosFidelityTest`, put the design's type card markup back over the pill for `pos-order-at-cashier` and `pos-takeaway-order-at-cashier`, with the reason `R3 (25 Dec): pill replaces the type card`. Run `tests/Browser/Fidelity/PosFidelityTest.php`. Expected: PASS ≤ 1%.
- [ ] **Step 5: Commit** `feat(pos): order type pill and one Waste button`.

### Task 2: No Hold — "Customer pays later" in the payment dialog (R3b)

**Files:**
- Modify: `resources/js/components/pos/order-summary.tsx` (remove the Hold button; `hold:` in the payload ~line 82 becomes `false`)
- Modify: `resources/js/components/pos/payment-dialog.tsx` (add the pays-later link)
- Test: `tests/Browser/HeldTakeawayEditTest.php` (update to the new flow), `tests/Browser/OrderSummaryFlowTest.php` (append)

**Interfaces:**
- Consumes: today's Pay now path (it places the takeaway with `thenPay`, then opens `PaymentDialog` for `bill_id`).
- Produces: a `PaymentDialog` prop `onPayLater?: () => void`. The link shows only for a takeaway bill with no payment yet.

- [ ] **Step 1: Write the failing test** `it('saves an unpaid takeaway to Open bills without cooking it')`:
  1. Takeaway for "Budi", Pay now, then in the dialog click the link "Customer pays later · save to Open bills".
  2. The dialog closes and the toast reads "Saved in Open bills under Budi". Open bills lists Budi; the order is `waiting`; `/kitchen` does not show it.
  3. Reopen Budi from Open bills, add French Fries, Pay now, pay cash. The kitchen shows one order card with both items, and the receipt has one pickup number.
- [ ] **Step 2: Run.** Expected: FAIL (no link; Hold still present).
- [ ] **Step 3: Implement** the link as a `variant="link"` button under the payment actions, and remove the Hold button and its copy. Update `HeldTakeawayEditTest` to reach the open takeaway through the new link instead of Hold. Its assertions about adding and removing items stay.
- [ ] **Step 4: Run** both browser files, plus `tests/Feature/PosTest.php tests/Feature/TakeawayLineTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(pos): Customer pays later replaces Hold`.

### Task 3: Print each guest's receipt from the split dialog (R8)

**Files:**
- Modify: `resources/js/components/pos/split-dialog.tsx` (split view rows ~lines 207-290; done view ~120-136)
- Modify: `resources/js/lib/printer.ts` (add `printReceiptInFrame(paymentId: number): Promise<void>`)
- Create: `app/Http/Controllers/BillReceiptsController.php`, `resources/js/pages/receipts/bill.tsx`, and route `GET /bills/{bill}/receipts` (`can:pos.order`)
- Test: `tests/Browser/SplitReceiptsTest.php` (create), `tests/Feature/ReceiptTest.php` (append)

**Interfaces:**
- Produces:
  - `printReceiptInFrame(paymentId)`: loads `/payments/{id}/receipt?print=1` in a hidden iframe and prints it (browser mode). In QZ mode it calls `printAfterPayment`.
  - `GET /bills/{bill}/receipts` renders every non-refunded payment's receipt, one `ReceiptPaper` each, with `break-after: page`, and `?print=1` auto-prints.
- [ ] **Step 1: Write the failing tests:**
  - Feature `it('shows every payment receipt of a bill on one page')`: a bill split in two payments → the page props hold 2 receipts in payment order. A Dapur user → 403.
  - Browser, in browser print mode, at 800 and 1440: split by item (Guest 1 Hamdi's fries, Guest 2 Agus's burger), Guest 1 pays cash.
    - The split view shows "Print Guest 1's receipt" on Guest 1's row (the name is used once Task 4 lands). Clicking it creates a hidden iframe whose src ends with `/payments/{id}/receipt?print=1`, and the dialog stays open with Guest 2's items still assigned.
    - The Paid badge is a button that does the same.
    - After Guest 2 pays, the done view shows "Print all receipts (2)", linking to `/bills/{id}/receipts?print=1`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the controller (reuse `ReceiptController`'s props builder: extract it into a private static `props(Payment $p): array`, or a small `ReceiptProps::of(Payment)` service used by both), the page, and the split-dialog buttons.
- [ ] **Step 4: Run** the tests, plus `tests/Browser/Fidelity` split cases. Expected: PASS ≤ 1% (the design's done view had "Print receipt": put its label back in the test, with the reason `R8 (25 Dec)`).
- [ ] **Step 5: Commit** `feat(pos): print each split guest's receipt, or all at once`.

### Task 4: Name each split guest (R9)

**Files:**
- Create: `database/migrations/2026_12_25_000001_add_guest_name_to_payments.php` (`string('guest_name', 40)->nullable()`)
- Modify: `app/Services/PaymentService.php` (store `split['name']` on split payments and shares), `app/Http/Requests/PayRequest.php` and `ShareRequest.php` (`split.name` / `name`: `nullable|string|max:40`), `app/Http/Controllers/ReceiptController.php` (guest label), `app/Http/Controllers/OrderHistoryController.php` (show the payer name), `resources/js/components/pos/split-dialog.tsx` (rename a guest)
- Test: `tests/Feature/SplitBillTest.php` (or the existing split feature test, append), `tests/Browser/SplitReceiptsTest.php` (append)

**Interfaces:**
- Produces: `payments.guest_name`. The receipt `guest_name` becomes `"{name} ({no}/{parts}) · bill {bill guest}"` when a name is set, else today's `"{bill guest} · Guest {no}/{parts}"`.

- [ ] **Step 1: Write the failing tests:**
  - Feature `it('prints the split guest name on that guest\'s receipt')`: pay Guest 1 with `split.name` "Hamdi" on Agus's bill → receipt `guest_name` "Hamdi (1/2) · bill Agus". Guest 2 with no name → "Agus · Guest 2/2". A 41-character name → 422.
  - Browser: tap "Guest 1", rename it "Hamdi" (inline input, max 40), and pay. The button reads "Print Hamdi's receipt". The receipt page at 58 mm width shows "Hamdi (1/2) · bill Agus" without horizontal overflow.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the column, validation, storage, labels and the rename UI (a pencil next to "Guest n", 40px target below 1280). Order History payment rows show the name when set.
- [ ] **Step 4: Run** the tests, plus `tests/Feature/RefundTest.php tests/Feature/PaymentTest.php` (the receipt label is unchanged without a name). Expected: PASS.
- [ ] **Step 5: Commit** `feat(pos): name each split guest; the name prints on their receipt`.

### Finish

- [ ] Run the full suites serially. Open a PR into `development` and merge when green. Tell the user how the new takeaway and split flows work.
