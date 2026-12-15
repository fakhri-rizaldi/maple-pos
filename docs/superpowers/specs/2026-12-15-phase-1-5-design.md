# Phase 1.5 · Operational readiness — design

Status: approved by the user 2026-12-15 (scope + schedule). Demo to the mentor on Thursday 2026-12-17.

## Intent
Phase 1 can sell, but only for cash, and the owner cannot look back at yesterday. Phase 1.5 makes the cafe runnable day to day and demo-able: non-cash payments recorded by hand, a history of orders, the shift cash recap, and a sales report. All three screens already exist in the FigCraft design (pages 16 Order History, 17 Shift Logs, 18 Sales Report), so they are built to the design like the rest of the app.

## Goals
1. ~~**Payment methods Cash / QRIS / Debit (manual).**~~ **Deferred by the user (2026-12-15): cash only for now.** Original scope kept for later: No gateway. The cashier picks the method in the payment dialog; for non-cash, received = total and no change is shown. The Owner (permission `settings.outlet` or the existing settings permission that guards outlet settings) switches methods on/off in Settings. Receipt shows the method. Shift expected cash keeps counting cash only (already true in `ShiftService`).
2. **Order History** (`/orders`, permission `reports.orders`): orders by business day (default today), search by order/bill number, filter by status and payment method; detail panel with items, status timeline, payment; actions: reprint receipt (existing receipt page), refund (existing `POST /payments/{payment}/refund` with approver PIN), void (existing `POST /orders/{order}/void`). Nav item under POS as in the design.
3. **Shift Logs** (`/shifts`, permission: Owner + `pos.shift` sees own shifts; Owner sees all): each shift with cashier, opened/closed, opening cash, sales per method, expected vs counted cash, difference, note. Existing Clock In / Close Shift actions stay where they are; the page may also expose them as in the design if trivial.
4. **Sales Report** (`/reports/sales`, permission `reports.sales`): date range (presets Today / This week / This month / custom) compared with the previous equal range; gross sales, discounts, tax, service, refunds, net; split by payment method; sales by hour/day chart; top items. New "Reports" nav group as in the design (only Sales Report; Attendance and Insights stay hidden).
5. **Demo data**: a seeder that writes ~2 weeks of realistic paid/voided/refunded orders across methods and shifts, for local/staging demo only (refuses production unless `DEMO_RESET_ENABLED`, like the existing demo reset).

## Non-goals
Payment gateway, export to file (`reports.export` stays unused; Export buttons hidden), Customers, Attendance, Insights, stock (Phase 2), guest split, takeaway pickup dialog.

## Constraints
- Same stack and conventions as Phase 1; Pest feature tests for every new controller/query; money math stays in `PaymentService` / existing services.
- Design fidelity rules from `2026-12-13-design-fidelity-design.md` apply: references exported at 1× from FigCraft (pages 16–18), gate ≤ 1%, masks only for time/dates/QR and features that don't exist.
- Business day and timezone (Asia/Jakarta) use the existing `BusinessDay` helper.
- Reports must not N+1; aggregate in SQL.
- RBAC: every new route behind its permission; Kasir keeps `reports.orders` (already seeded), not `reports.sales`.

## Approaches considered
| | Approach | Trade-off | Picked |
|---|---|---|---|
| A | Phase 1.5 first (operational) | Small (DB already has payment_method_id, shift difference); demo shows full sell → report loop | **Yes** (user: deadline Thursday, I set the schedule) |
| B | Phase 2 stock first | Roadmap order, but cafe still cash-only; bigger | No |
| C | Mix (payments + Stock Opname) | Two half features for the demo | No |

## Left to the builder
Exact queries, component reuse (Order Row, Shift Row, Stat Card, Chart Bar, Timeline Step exist in the kit/design), seeder shape.
