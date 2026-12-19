# R6 stage 1 - Owner @ 375x812 audit (raw: audit.json, screenshots r6-*.png in this folder)
No page scrolls sideways (scrollWidth 375 everywhere). Data is DemoSeeder (mostly empty today), so real-data tables may look worse.

## Per page
- Dashboard - minor. `pages/dashboard.tsx` (~l.188 "Sales by hour"): 24 hour labels collide ("04050607..."); empty-state text overlaps the dashed baseline in the Today's Overview mini-chart; Close Shift / View Menu are 38px high. Fix: show every 4th-6th hour label on <640px; give empty state its own row.
- Insights - minor. "Open Goods Receipt" link 26px high, Refresh 38px. Fix: min-h-10 on the link/button.
- Sales report - minor. Layout good. "By quantity/By revenue" toggles 26px high; date/compare/Export 38px. Fix: bigger touch height (size lg) on mobile.
- Orders history - minor. Filter tabs row (All/Completed/Open/Voided/Refunded) scrolls inside its own box, but "Voided/Refunded" are cut off with no fade or hint; tabs 28px high. `pages/orders/index.tsx`. Fix: edge fade or wrap; h-10 tabs.
- Shifts - OK. Table 1086px wide scrolls inside container (right edge 338). Table shows only Cashier + Date at 375, so Owner must scroll to see cash difference. Fix (optional): card list on mobile.
- Stock history - minor. Table scrolls in container. 16 small targets (filter tabs 28px, "In" tab 39px wide). `pages/stock/history.tsx`.
- Attendance - broken-ish. `pages/reports/attendance.tsx`: subtitle is squeezed into a ~60px column next to the month select + Export (12-line wrapped text); week tab row overflows (right 595) inside a scroller; "Previous week" arrow is 24x24; week tabs 28px; grid shows only the Staff column + 1 day at first view; "vs previous period" caption cut off in the stat card. Fix: stack header (subtitle full width below actions) under md; larger arrows.
- Customers - minor. Tabs 28px; search input 18px tall (the wrapper is bigger, so OK). `pages/customers/index.tsx`.
- Stock opname review (approver) - BROKEN. `pages/stock-opname/review.tsx`: header title column collapses to ~70px ("SO- / 0001 / . / Audit", metadata one word per line) because the action buttons sit in a non-wrapping row; "Approve and post" button runs off screen (right 399). Table (916px) is in a scroller but only Ingredient + System visible; Counted / Difference / Reason (the approval info) are hidden off to the right; "Pick a reason" select 28px. Fix: stack header + full-width sticky approve bar on mobile; render lines as cards (name, system->counted, diff, reason) under md.
- Goods receipt view - OK/minor. Read-only form fits; the lines table (840px) shows only Ingredient + Purchase unit, so qty/price are off-screen. Fix: card list under md or hide Purchase unit col.
- Goods receipts list - BROKEN. `pages/goods-receipts/index.tsx` (l.147 filter row, l.158 `ml-auto` supplier select, l.185 `overflow-hidden` wrapper): the card is wider than the viewport (right 740) and the supplier filter is at right 720, off-screen; table is cut at the right (Supplier truncated "CV Segar Da", Items/Total/Status unreachable) with NO scroll container (overflow-hidden, not auto). Cause: flex child lacking min-w-0 inside a flex-1 card, so content min-width pushes it. Fix: min-w-0 on the card, overflow-x-auto on the table wrapper, flex-wrap filters.
- Stock opname list - minor. Tabs row clipped (Posted 0 at right 429) in its scroller; "Continue count" 38px.
- Notification bell panel - OK. Opens under header, fits width (fits 375), no overflow. "Mark all read" 26px, tabs 28px high. Fix: h-10 on those.
- Refund approval prompt - not reached (no refund pending in seed); not audited.

## Cross-cutting
- Default Button (h-38) and pill tabs (h-28) and some 24-26px icon buttons are under 40px everywhere; fix once in `components/ui/button.tsx` (mobile min-h-10) and the shared pill-tab component.
- Pill-tab rows scroll in their container without a visual cue (orders, attendance, stock-opname).
- Wide tables scroll in their own container (good) but show only the first 2 columns; Owner-critical numbers are off-screen on opname review, goods receipt lines, shifts.

## Priority
1. Stock opname review header + approve button + hidden count/difference columns (review.tsx) - broken, it is the main phone approval.
2. Goods receipts list overflows card, filter and columns unreachable (goods-receipts/index.tsx).
3. Attendance header squeeze + week tab overflow + 24px arrows.
4. Mobile card/summary layouts for wide tables (opname lines, goods receipt lines, shifts, stock history).
5. Touch targets <40px: Button, pill tabs, icon buttons (global).
6. Dashboard "Sales by hour" label collisions and empty-state overlap.
7. Scroll affordance (fade) on pill tab rows (orders, attendance, opname).
