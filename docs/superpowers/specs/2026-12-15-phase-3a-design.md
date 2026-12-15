# Phase 3a · Customers, split bill, delete, export — design

Status: approved by the user 2026-12-15 (3a before 3b; CSV export).

## Intent
Close the remaining transaction/reporting gaps from the FigCraft design: know returning guests, let a table pay per guest, clean up the catalogue, and take data out for the accountant.

## Goals
1. **Customers** (Master Data › Customers, FigCraft p.24 `customers_list`, `customer_detail`; permission: a new `master.customers` for Owner/Admin, seeded):
   - Created/updated from orders: QR orders (name required, phone optional) and takeaway (name at the cashier). Same normalised phone (E.164-ish, digits only, leading 0 → 62) = same customer; no phone → a visit-only guest, not linked.
   - Columns per design: name, phone (masked except last 4 for roles without `master.customers`), visits, total spent, last visit, Regular badge. Regular = ≥ N visits in the last D days (Parameters: `customer_regular_visits` = 8, `customer_regular_days` = 90).
   - Detail panel: visit history (orders), totals, favourite items.
   - **No Add button.** **Remove personal data** (UU PDP): anonymise name → "Removed guest", phone → null, keep orders/amounts for reports; irreversible; audited; behind `master.customers`.
   - Dashboard **New Customers** column replaces the placeholder: customers whose first visit is in today's business day (vs yesterday same window, like the other cards).
   - Phone numbers are never sent to external services (Gemini later).
2. **Guest split bill** (POS, keys `pos-split-by-item`, `pos-split-pay-share`, `pos-split-all-paid` — un-skip them):
   - Split by item per guest: assign bill lines (or qty units of a line) to Guest 1..N; each guest pays their share; the dialog stays open between payments; an all-paid summary at the end; each guest's payment is a normal `Payment` (receipt per guest available).
   - **Split equally**: total ÷ N guests (remainder rupiah to the last guest), each pays in turn.
   - Discounts/tax/service/rounding computed per payment through the existing `PaymentService` (no new money maths elsewhere). Shift cash, Sales Report and Order History keep counting each payment once.
3. **Delete menu items and ingredients**: hard delete only when never referenced (no order lines / recipe lines / stock movements / receipts); otherwise **archive** (hidden from lists, POS and pickers; reports and history intact; can be restored). Menu row "more" (…) menu and "Delete item" per design; ingredient "Delete" likewise.
4. **CSV export** (`reports.export`): Order History, Sales Report (summary + by day/hour + top items as sections or separate files), Stock History — respecting the current filters; UTF-8 with BOM (Excel-friendly), `;`-free plain CSV with quoted fields; Rupiah as integers; streamed (no memory blow-up). Export buttons per design (currently masked) are shown to permitted roles.

## Non-goals
Excel/xlsx; customer marketing (broadcast); loyalty points; 3b items.

## Constraints
Same as previous phases: FigCraft fidelity ≤ 1% (unmask what is built), money only via `PaymentService`, RBAC tests, no N+1, migrations safe on staging data (backfill customers from existing orders with names/phones).

## Approaches
| | Approach | Picked |
|---|---|---|
| A | 3a (transactions & reports) then 3b (people & ops) | **Yes** (user) |
| B | Everything in one phase | No — too large to review safely |
CSV vs xlsx: CSV picked (no dependency, streams large data).

## Left to the builder
Schema (customers table + order link), phone normalisation details, archive flag name, CSV column sets.
