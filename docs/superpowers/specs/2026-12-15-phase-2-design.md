# Phase 2 · Stock control — design

Status: approved by the user 2026-12-15. Merge to `development` only after the final review passes; the Thursday 2026-12-17 mentor demo stays on Phase 1.5 if Phase 2 is not ready.

## Intent
Phase 1 tracks stock through sales and goods receipts only. The owner cannot count the shelves, log spoilage, see what to buy, or see what is owed to suppliers. Phase 2 closes the stock loop, built to the FigCraft design (page 26 Stock Opname, page 30 Parameters, and the elements hidden on pages 21, 25, 28, 29 and the POS takeaway paid state).

## Goals
1. **Parameters** (`/parameters`, `master.parameters`, design p.30): editable lists — units & packaging (base units locked), ingredient and menu categories, table areas, reasons (void, refund, waste, opname, order reject), supplier payment terms. In-use values can't be deleted, only deactivated. Groups for features that don't exist (shift templates, leave types, payment methods) are hidden. Existing hard-coded lists that these replace are switched to read from Parameters.
2. **Stock Opname** (design p.26, three screens: list, counting, review): start a count (all / category / chosen items); blind count (system qty hidden) by `stock.opname`; submit; Owner/`stock.opname_approve` reviews differences with a reason and approves; posting sets stock to the counted qty via `StockLedger` "Opname adjustment" movements (average cost unchanged). Sales during an open count are added to the system qty at review time.
3. **Waste logging** (`stock.waste`): log spoiled/dropped ingredient qty with a reason; `StockLedger` "Waste (spoiled)" movement. No dedicated design screen: a "Log waste" action on Stock History opening a dialog built from kit components (builder's call on exact placement, documented).
4. **Suggested to buy** (card on Goods Receipt list, design p.28) + ingredient field **"Buy every"** (days, default 7):
   `need = daily_usage × (lead_time + buy_every) + min_stock`; `daily_usage` = average base-unit consumption (sales + waste) over the last 14 business days from the stock ledger; `buy = max(0, need − stock)` rounded **up** to the ingredient's main purchase unit size; colour by days of stock left (≤2 danger, ≤4 warning); sorted by days left; top 5; "Enough until {date}" when buy = 0. Phase 4 replaces `daily_usage` with the forecast. **No WhatsApp sending** (cut by the user).
5. **Supplier payment terms & "Payment due"** (design p.29 card): terms from Parameters (e.g. Cash, Transfer · 14 days); due date = posted receipt date + term days; card shows total due / overdue; mark a receipt paid (new `paid_at`).
6. **Goods Receipt+**: "Photo of note" upload on a receipt (same storage/limits as menu photos) and a receipt-level "Discount" row that lowers the total and the cost basis proportionally.
7. **Takeaway pickup-number dialog** (pos-takeaway-paid key): after paying a takeaway on /pos, show the design's dialog with the pickup number and a "Print receipt" action instead of redirecting to the receipt page. Auto-print behaviour preserved via the action.
8. **Category photos**: menu categories get an optional photo (Parameters › Menu categories); POS category tiles show it per design.

## Non-goals
WhatsApp sending; forecast-based buying (Phase 4); QRIS/Debit; shift templates/leave (Phase 3).

## Constraints
- All stock changes go through `StockLedger` (single source); Stock History shows the new movement types.
- RBAC via existing permission keys; every new route/action tested.
- Fidelity: references exported headlessly from the saved `.figcraft` (pages 26, 30, and re-export/unmask the affected keys); gate ≤ 1%; masks only for time/dates/QR and features that don't exist.
- Money/qty integers & decimals as today; no N+1 on list pages.

## Approaches
| | Approach | Picked |
|---|---|---|
| A | Everything in the roadmap now, merged only after review; demo falls back to Phase 1.5 | **Yes** (user) |
| B | Only Stock Opname before the demo, rest later | No |

## Left to the builder
Schema details, migration of hard-coded lists to Parameters, exact waste dialog placement, PNG/fixture states.
