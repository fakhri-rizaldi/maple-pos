# R6 stage 2 - Cashier on tablet audit (read-only)

Viewports: 744x1133, 800x1280, 1024x768. 14 states each (42 total). Screenshots: shots/r6c-<vp>-<nn>-<state>.png. Raw metrics: metrics-<vp>.json.
Totals: BROKEN 8, MINOR 24, OK 10. No sideways page scroll, no element beyond the right edge, no dialog taller than the viewport, no clipped text in any state.

## Root cause of every BROKEN
Page layout is `lg:flex-row` (resources/js/pages/pos/index.tsx line ~160) and Order Summary is `w-full` until `lg:` (resources/js/components/pos/order-summary.tsx line ~128). lg = 1024, so 744 and 800 get the STACKED phone layout.
- 744: menu grid 712 wide x 994 high (3 cards/row), then Order Summary 712 wide starting at y=1094 of 1133. Cart is below the fold; the cashier must scroll ~1000px after every Add.
- 800: sidebar rail 106px + menu 659 wide x 1006 high, summary starts at y=1045 of 1280. Same problem.
- 1024 landscape: side by side (menu 479 wide, 2 cards/row; summary sticky 380 wide, bottom 752 of 768). Works.
- 744-767 phone `max-md:` sizing: no sidebar (hamburger), 40px targets inside drawers/dialogs (0 small targets in Incoming/Ready/Not served). It is not the cause of broken layout; the problem is the `lg:` threshold. Side effect at 744: toolbar wraps and the red "2" Incoming badge drops to its own line.

## Per state x viewport
Legend: B broken, m minor, OK.

| State | 744 | 800 | 1024 | Problem / file / fix |
|---|---|---|---|---|
| 01 Start shift modal | m | m | m | 744: Close 24x24; quick-amount chips (Rp 300.000/500.000/1.000.000) 92x26 at 800/1024. clock-in-dialog.tsx: chips h-10, Close size-10 |
| 02 POS empty | B | B | m | stacked, summary off-screen (above). 1024: Open bills/Ready/Incoming 38px high; Favourite hearts 24x24, search input 18px inner. menu-grid.tsx toolbar, index.tsx |
| 03 Dine-in cart (3 lines, 1 takeaway on) | B | B | m | stacked; cart row = 91px (name + Takeaway switch + Add note on 3 rows) so 3 lines = 280px, fine when side by side. Quantity stepper -/+ ~20px (quantity-stepper.tsx) |
| 04 Takeaway cart | B | B | m | same; rows 65px. Hold/Pay now ok (>=40). Mode toggle "Takeaway" tiny text-link |
| 05 Incoming panel | OK | m | m | sheet 460 wide, scrolls itself. 800/1024: tabs "New 2" 28px high, Reject/Accept 38px. incoming-orders.tsx, Tabs |
| 06 Ready panel | OK | m | m | tabs All/Dine in/Takeaway 28px high, Mark as served 38px. ready-to-serve.tsx |
| 07 Open bills drawer (4 bills) | m | m | m | "Orders on T3 Joko" expander 36x40 (744) / 36x26 (800,1024); Close 36x36. open-bills.tsx, pos-panel.tsx PosSheet close button |
| 08 Bill mode (tap card) | B | B | m | at 744/800 the loaded bill is below the fold, cashier sees only the menu after tapping a card (no scroll-to-summary). Already-ordered rows, status chips, Takeaway switches render fine in the summary; -/remove buttons are max-md 40px at 744 (w-[26px] otherwise). 1024: ok layout |
| 09 Not served confirm | OK | OK | OK | 480 wide, buttons 38-40px |
| 10 Payment cash | m | m | m | PosDialog sets inline `maxWidth: 780` which overrides `max-w-[calc(100%-2rem)]`, so at 744 the dialog is edge to edge, 0 margin (and 860 for no-discount variant). Rp/% toggle 31x24 and 25x24; discount inputs 134x20 inner (hit area ~36). payment-dialog.tsx L109, pos-panel.tsx PosDialog |
| 11 Payment, discount % | m | m | m | same as 10 |
| 12 Payment QRIS | m | m | m | same; QRIS image view 512-514 high fits all viewports |
| 13 Split by item | m | m | m | dialog edge to edge at 744 (width 640/860); guest +/- and assign circles 32x32. split-dialog.tsx |
| 14 Receipt page (after pay) | OK | OK | OK | fits; at 800/1024 Back to POS and Print are 38px high; 744 gets 40px. receipts/show.tsx |

(State 15 in the raw metrics used a wrong URL and is ignored; receipt covered by 14.)

## Prioritized fixes
1. POS layout breakpoint: make index.tsx use side-by-side from 744 (e.g. `min-[744px]:flex-row`) and OrderSummary `min-[744px]:sticky min-[744px]:h-[calc(100dvh-...)] min-[744px]:w-[340-380px]`. Highest impact; kills 8 broken states. Budget: at 744 with no sidebar the menu gets ~350px = 1 card per row at 182px, so shrink summary to ~320 and use a 160px card or a 2-col compact card at <1024.
2. Sidebar rail at 800/1024 costs 106px; at 744-1023 consider hiding it behind the hamburger (as phone) so menu grid keeps >=2 cards.
3. Bill mode: on load of a bill, scroll Order Summary into view (or on stacked layouts pin a bottom bar with total + Pay bill).
4. PosDialog/PosSheet: use `max-w-[min(width,calc(100%-2rem))]` instead of inline maxWidth so dialogs keep a 16px margin at 744.
5. Touch targets: apply the stage-1 `max-md:` 40px sizing at tablet too (use the new 744 breakpoint, not md): Open bills/Ready/Incoming (38px), QuantityStepper -/+, Rp/% toggle, Orders-on expander, Tabs (28px), Reject/Accept, split assign/guest circles (32px), discount inputs, Favourite hearts (24px), quick-cash chips (26px).
6. Header toolbar at 744: keep the three buttons + badges on one row (badges overlaid on the buttons) so "2" does not orphan.
