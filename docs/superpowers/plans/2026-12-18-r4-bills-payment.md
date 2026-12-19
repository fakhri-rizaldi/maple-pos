# R4 · Bills & payment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Open-bill count + notifications (#3a/#3b), split by item only (#6), static QRIS (#9), confirm paying before Served + table stays occupied (#5), and open bills loaded and paid in the Order Summary (#8).

**Architecture:** Server changes stay in the existing services (`OrderService`, `PaymentService`, `NotifyEvents`, `Table`/`TableController`, `SettingController`). Payment method becomes an explicit `method` on `PayRequest` (`cash` default, `qris`). Occupancy becomes "an open bill, or today's paid dine-in bill with an order not yet served". The POS gets a "bill mode" in `OrderSummary`; payment keeps using `PaymentDialog` / `SplitDialog`.

**Tech Stack:** Laravel 12 + Inertia React/TS, Tailwind v4, Pest 4 (+ browser), Reverb/Echo.

**Spec:** docs/superpowers/specs/2026-12-18-revisi-mentor-design.md (section R4)

## Global Constraints
- Branch `rev/r4-bills-payment` from `development`. No AI attribution lines in commits. Do not push.
- UI copy English, exactly as quoted below.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests.
- Fidelity ≤ 1%; intended layout changes get a tight mask or hide only the new element, with reason. Never raise the limit.
- Money only through `PaymentService`; every payment counted once; idempotency keys kept.
- Migrations additive; never migrate:fresh/refresh/reset, db:wipe, db:seed on the dev DB.
- Keyboard works, accessible names, reduced motion respected.
- Existing tests broken by an intended change are updated in the same task with the reason; never weakened otherwise.
- Since R1–R3: `/pos` without a shift auto-opens Start shift; numeric fields use `lib/numeric.ts`; `SegmentedToggle` exists; `TableRow onOpen`.

## Review Focus
1. Paying early must never free a table whose guests still wait for food; and must never block the same guest from ordering more. Pinned in Task 4.
2. A QRIS payment must not count into the cash drawer and must record change 0, received = total. Pinned in Task 3.
3. A bill already split equally (legacy data) must still be payable to the end. Pinned in Task 2.
4. Bill mode: if the loaded bill closes or changes on another device, the summary must not keep sending to a closed bill. Pinned in Task 5.
5. A cashier "Hold" takeaway must not fire the QR-waiting popup (existing bug found during mapping) nor double-fire the new bill events. Pinned in Task 1.

## Rulings (controller, before execution)
- **Ruling R4-1 (#5 occupancy vs "new bill refused"):** a table stays occupied while its paid bill has unserved orders, but a new cashier order at that table is **allowed** and opens a new bill pre-filled with the same guest name (the seated guest ordering more). Refusing would block the common "pay first, then order dessert" case. Table management (deactivate/delete) is refused while occupied, as today for open bills.
- **Ruling R4-2 (#6 legacy equal splits):** remove the Equally option and the ability to *start* an equal split. `payShare` stays only to finish a bill whose `split_mode` is already `'equal'`; the split dialog shows the equal flow only for such a bill.

---

### Task 1: Open-bill count and bill notifications (#3a, #3b) (reviewed)
**Files:** `app/Services/NotifyEvents.php`, `app/Services/OrderService.php` (`place` ~74-95, `accept` ~118-128, `release` ~258, `announce` ~296-317), `resources/js/pages/pos/index.tsx` (Open bills button ~:139); tests `tests/Feature/BillNotificationsTest.php`, `tests/Feature/NotificationTest.php` (event list), a browser assertion for the badge.

- Badge: the Open bills button shows the count of `open_bills` as `Open bills` + existing `Badge` with the number (hide at 0). Live via existing LIVE reload.
- Events (group Orders), exactly:
  - `bill_opened`: label "New open bill", hint "First order of a table or an unpaid takeaway".
  - `bill_items_added`: label "Items added to an open bill", hint "Another order joins an open bill".
  - Both: `how` 'Popup', `roles` ['Owner','Kasir'], `permission` null, `open` 'pos.order', `tone` 'info', `icon` 'info', `needs_action` false, `bell` true, `skip_actor` true.
- Fire (via `Notify::safely`, dedupe key `order:{id}:bill`), when an order joins a bill's ON_BILL set:
  - cashier dine-in `place` (status pending) and QR `accept`; cashier takeaway **Hold** (`place` waiting takeaway from the cashier).
  - first = no other order on the bill already in ON_BILL (or, for a held takeaway, the bill is new) → `bill_opened`, title "Open bill · {table|Takeaway} · {guest}", detail "{n} items"; else `bill_items_added`, title "Items added · {table} · {guest}", detail "+{n} items (order {k})" where k = position of this order on the bill.
  - Not on QR `place` (waiting) — that keeps `qr_order_waiting` only.
- Fix: a cashier takeaway Hold must not call `announce('qr')` (no `qr_order_waiting` popup for the cashier's own hold).
- Tests: dine-in first order → `bill_opened` for another Kasir and the Owner, not the actor; second order → `bill_items_added` with "(order 2)"; QR order fires nothing new until accepted, then `bill_opened`/`bill_items_added`; Hold → `bill_opened`, and no `qr_order_waiting`; the events appear in the Settings matrix (NotificationTest event list updated). Browser: badge shows 2 with two open bills.
- Commit `feat(pos): open-bill count and bill notifications`.

### Task 2: Split by item only (#6) (reviewed)
**Files:** `resources/js/components/pos/split-dialog.tsx` (mode state :32, Tabs :208-209), `resources/js/components/pos/payment-dialog.tsx` (hint :99), `app/Services/PaymentService.php` (`payShare` :131), `app/Http/Controllers/PaymentController.php` (`share`), tests `tests/Feature/SplitBillTest.php`, `tests/Browser/DineInFlowTest.php` (equal flow :94-103).

- UI: remove the Split by tabs; the dialog is by-item only — except when `bill.split?.mode === 'equal'` (legacy), where it shows the existing equal flow to finish it (Ruling R4-2).
- Payment dialog hint "Pay in parts: equally or by item" → "Pay in parts: by item".
- Server: `payShare` refuses unless `$bill->split_mode === 'equal'` with message "Split by item instead." (422). Keep route/request.
- Tests: starting an equal split is refused; a bill already `split_mode='equal'` (set up directly) can still be paid to the end; by-item scenario: guest A pays their items, guest B's table orders more (new lines unassigned), B pays, bill closes. Rewrite DineInFlowTest's equal-split step as a by-item split (reason in commit).
- Commit `feat(pos): split bills by item only`.

### Task 3: Static QRIS (#9) (reviewed)
**Files:** `app/Http/Controllers/SettingController.php` (logo pattern :65, :94-95, :113-119, index :36-41), `resources/js/pages/settings/index.tsx` (new section `payment`), `app/Http/Requests/PayRequest.php` (+ `method`), `app/Services/PaymentService.php` (method lookup :96), `payment-dialog.tsx`, `split-dialog.tsx`, `soon-method.tsx`, shifts close summary; tests `tests/Feature/QrisTest.php`, browser `tests/Browser/QrisPaymentTest.php`.

- Settings → **Payment** section (permission `settings.outlet`): "QRIS image" upload (png/jpg/jpeg, max 2048 KB), preview, remove. Stored like the logo (`store('qris','public')`, setting key `qris_image_path`, old file deleted). Saving an image sets `payment_methods` QRIS `is_active = true`; removing sets it false. Index prop `qris_url`.
- `PayRequest`: `method` nullable `in:cash,qris` (default cash). `PaymentService::pay` resolves the method by name (`Cash`/`QRIS`) and `is_active`; QRIS: `received = total`, `change = 0`, ignore client `received`. Inactive QRIS → 422 "QRIS is not set up.".
- Payment UI (payment-dialog, split-dialog per guest): QRIS tile/row enabled when `qris_url` exists (shared via the POS page props). Choosing QRIS shows the image large with "Pay exactly Rp {total}" and buttons **Cancel** (back to method choice) and **Payment received** (submits `method: 'qris'`). No reference number. Debit stays coming soon.
- Shift close dialog and shifts page show a QRIS total next to cash when > 0 (reuse `ShiftLogController::sales()` per-method data or add a `qris` total to the close summary).
- Tests: no image → QRIS disabled / server 422; with image → takeaway paid by QRIS records method QRIS, change 0, received = total, and `ShiftService::expectedCash` excludes it; sales report method breakdown includes QRIS; settings upload sets QRIS active and remove sets inactive. Browser: pick QRIS → image + "Pay exactly" visible → Payment received → paid.
- Commit `feat(payments): static QRIS`.

### Task 4: Confirm paying before Served; table stays occupied (#5) (reviewed)
**Files:** `app/Models/Table.php` (`hasOpenBill` :31 → add `isOccupied()`), `app/Http/Controllers/TableController.php` (:102-114), `app/Http/Controllers/PosController.php` (`tables` prop :53-60), `app/Services/OrderService.php` (`openBillFor` :417-427), `resources/js/pages/pos/index.tsx` (payment entry), new `resources/js/components/pos/confirm-unserved.tsx` (or inline `PosDialog`); tests feature + browser.

- Occupied = an open bill, **or** a paid dine-in bill of today's business date with any order in pending/cooking/ready (not served). Use it for: tables page status, `assertNoOpenBill`-style guard (rename message to "Table {name} is in use"), POS `tables` prop (guest from that bill so `seated` shows).
- `openBillFor`: a table occupied only by such a paid bill → new bill for the same guest name (Ruling R4-1).
- Confirm before payment (all dine-in payment entries, including Pay bill from Task 5): if any accepted line on the bill is not served → `PosDialog` "Not served yet" with text "{n} items not served yet ({x} Cooking, {y} Pending). Take payment now?" (omit zero parts; include Ready as "{z} Ready") and buttons **Cancel** / **Take payment**. No dialog when all served, none for takeaway.
- Kitchen flow and `order_ready` unchanged after payment.
- Tests: pay with a cooking order → table still occupied (POS `tables` shows guest; tables page "In use"); marking it served → free; a new cashier order at that table after early payment → new bill, same guest; deactivating the table while occupied → refused. Browser: Pay on a bill with a cooking order shows the confirm; Cancel keeps the dialog closed; Take payment proceeds.
- Commit `feat(pos): confirm paying before served; table stays in use until served`.

### Task 5: Open bills load into the Order Summary (#8) (reviewed)
**Files:** `resources/js/pages/pos/index.tsx`, `resources/js/components/pos/order-summary.tsx` (buttons :173-183), `resources/js/components/pos/open-bills.tsx` (card :34-48, Pay :43), `app/Http/Controllers/OrderController.php` (only if a flash/`bill_id` is needed); tests browser `tests/Browser/BillModeTest.php`, update `DineInFlowTest`, `TakeawayFlowTest`, `BundleFlowTest`, `VoidFlowTest`, `OpenBillsSearchTest`, POS fidelity.

- Drawer: the whole bill card is tappable (button semantics, accessible name "Open bill {table|Takeaway} {guest}"); tapping closes the drawer and loads the bill. Remove the card's Pay button. Void buttons on order rows stay and don't load the bill.
- Bill mode (`OrderSummary` receives `bill: OpenBill | null` and `onExit`):
  - Header "{table|Takeaway} · {guest} · Open bill" with ✕ (`aria-label="Close bill"`) → `onExit`, empty cart.
  - "Already ordered": read-only lines (qty × name, price, status chip Pending/Cooking/Ready/Served/Waiting); no remove/qty controls.
  - "New items": menu taps add here; table/guest fixed to the bill.
  - Total of the whole bill (existing lines + new items, via `quote`).
  - Dine-in buttons: new items present → only **Send to kitchen** (posts an order to this bill as today); none → **Pay bill** (opens the Task 4 confirm when needed, then `PaymentDialog`/`SplitDialog` as today).
  - Takeaway bill (held, unpaid): button **Pay now** (pays the held order; no new items for a held takeaway — menu taps disabled with hint "Paid takeaways can't change; start a new order.") .
  - Live: on each LIVE reload, refresh the loaded bill from `open_bills`; if it is gone, leave bill mode and toast "This bill was closed on another device."
- Outside bill mode: a new dine-in order shows only **Send to kitchen** (remove the combined Pay); takeaway keeps **Hold** + **Pay now** unchanged.
- Tests (browser): tap a bill card → its lines with statuses show; add an item → only Send to kitchen → after sending, Pay bill shows → paying (with a cooking order) runs the confirm; drawer has no Pay button; a new dine-in order has no Pay button; takeaway still shows Hold + Pay now; a held takeaway loads and pays via Pay now; closing the bill on another session while loaded → toast and exit (simulate by paying via service then waiting for the poll).
- Update existing flow tests to the new path (open drawer → tap card → Pay bill), reasons in the commit. Fidelity: `pos-open-bills` (no Pay button), `pos-order-at-cashier` (button block) — tight masks with reason "R4 #8".
- Commit `feat(pos): open bills load and pay in the Order Summary`.
