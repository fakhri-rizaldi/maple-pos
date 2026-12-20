# R6 stage 3 - Dapur (kitchen) tablet audit
Login: budi (Dapur). Viewports 744x1133, 800x1280, 1024x768, 1280x800. Data: 10 orders (5 pending / 3 cooking / 2 ready), takeaway lines, 1 bundle, notes; draft receipt 6 lines; opname 7 lines.
Screenshots + raw JSON: this folder (kitchen-<state>-<WxH>.png, raw-<WxH>.json). Sideways page scroll: 0px in all 28 cells. No element beyond right edge outside scroll containers. No dialog taller than viewport.
Note: "Order type" tabs share aria-label prefix "Order " so btnMinH 28 in raw KDS data is the tabs, not ticket buttons; Start/Ready buttons are 44px (OK).

## Per state x viewport  (OK / minor / broken)
| State | 744x1133 | 800x1280 | 1024x768 | 1280x800 |
|---|---|---|---|---|
| KDS (/kitchen) | minor | minor | minor | minor |
| Waste dialog | OK | OK | OK | minor |
| Goods receipt draft | broken | broken | broken | minor |
| Receipt + Add line | broken | broken | broken | minor |
| Opname count sheet | broken | broken | minor | minor |
| Receipts list | minor | minor | minor | minor |
| Notifications bell | OK | minor | minor | minor |
Totals: broken 5, minor 18, OK 3 (of 28 non-deduped cells; KDS-scrolled variant identical to KDS).

## Findings
KDS - resources/js/pages/kitchen/index.tsx, components/maple/kitchen-ticket.tsx
- Portrait 744/800: one column; 3 (744) / 4 (800) tickets fully visible; Pending column is 1684px tall, so Cooking/Ready are 2-3 screens down with no jump. Ticket min width 259px (landscape) fine. Fix: add status jump chips/sticky counts in portrait, or 3 cols from 744 with smaller ticket.
- Landscape 1024/1280: 3 columns scroll internally, 6 tickets visible, Start/Ready reachable by scrolling the column (column scrolls independently; 2 columns scrolled-clipped by design). OK.
- Order-type tabs 28px high at >=768 (All/Dine in/Takeaway), Log waste 38px, sound bell IconButton 36px; at 744 the account-menu trigger is 32px. Fix: use pos-touch/max-md sizing on header controls (kitchen header is outside POS layout so pos-touch never applies), account trigger min-h-10.
- Fixed "Tap to enable sound" banner (bottom-6, centered) overlaps the bottom of tickets/Start-Ready buttons in 1024x768 (covers the Cooking column button). Fix: dock it in the header or make it dismissible/auto-hide, or add bottom padding to columns while muted.
- Takeaway badge, bundle indent, notes wrap fine; no clipped text.

Waste dialog - components/pos/waste-dialog.tsx
- 744-1024: all controls >=40px (OK). 1280x800: Close 36, selects/inputs 38, submit 38 (below 40 as pos-touch stops at <1280; acceptable for desktop, minor for a 1280 tablet). Fix: raise pos-touch ceiling to <=1280 for kitchen/dialog surfaces or apply to dialogs generally.

Goods receipt draft/add line - resources/js/pages/goods-receipts/edit.tsx (table ~L304-455)
- Table min width 998px inside overflow-x-auto: container 670 (744), 617 (800), 841 (1024), 945 (1280). Line total is clipped ("Rp 1.800.") and the remove-line button/last columns are off-screen until the user scrolls the table sideways; no visible scroll affordance (scroll-cue not used here) -> broken at <=1024 for removing a line.
- Qty input 64x36, price 124x36, supplier/date/note inputs 38px (all <40). 744 also: header inputs 672x38. Fix: stacked line cards below ~1100px (as done for phone posted lines) or drop min-w to fit 617px by stacking Purchase unit under Ingredient; set inputs h-10 via pos-touch; add scroll-cue wrapper.
- "Pick ingredient" placeholder clipped (97>84px) in new line row. Fix: widen ingredient select col (min-w-40).
- 800x1280 and 1024: sidebar (icon rail ~98px) eats width; Clock in / Notifications buttons are 36px.

Opname count sheet - resources/js/pages/stock-opname/count.tsx
- 744/800: table scroll width 920 vs container 670/617; the Note column and its input are entirely off-screen with no cue (7 inputs beyond right edge), so notes can't be discovered. At 1024 table also scrolls (920 vs 841). 1280 fits.
- Counted input 36px high; Note input 15px high (borderless inline) and search "Find ingredient..." 18px -> tiny tap targets. "All/Not counted/Counted" tabs 28px at >=768 (53x28). Fix: min-h-10 for counted/note inputs and search wrapper, tabs size to 40 (max-md only covers <768), wrap table in scroll-cue or move note into a second row/cards under ~1100px.
- Save draft/Submit count 38px.

Receipts list /goods-receipts
- Receipt number links 60x20 (the row opens by click on row? links tiny), filter tabs 28px, New receipt 38px. Fix: make row tap target full-row (RowOpen exists) and tab size 40 on <1280.

Notifications bell (sidebar/header) - components/notifications/bell.tsx, app-sidebar.tsx
- Panel 420x185-200 fits viewport, positioned within bounds at all sizes (OK). Trigger 36x36 in the sidebar rail (800/1024/1280), Clock-in 36 (73x26 at 1280); at 744 header bell is within max-md sizing. Fix: size-10 for sidebar bell/clock-in below 1280.
- The Kitchen Display itself has NO notification bell (only a "play sound" bell) -> Dapur on /kitchen sees late/sold-out/ingredient-low alerts only via popups; bell list reachable only from other pages.

## Prioritized
1. Goods receipt line table (<=1024): last columns + remove button hidden behind unsignalled sideways scroll; inputs 36px. Stack as cards or fit 617px + scroll-cue.
2. Opname count: Note column off-screen at 744/800/1024 with no cue; Note input 15px, search 18px, counted 36px.
3. KDS portrait 744/800: Cooking/Ready columns 2-3 screens below Pending; add status jump/sticky summary.
4. KDS header controls (tabs 28, Log waste 38, sound bell 36, account 32@744) below 40px; kitchen layout is outside pos-touch.
5. "Tap to enable sound" fixed banner covers the Ready/Start button in 1024x768 landscape.
6. Tabs 28px at 768-1279 everywhere (receipts list, opname) - max-md rule leaves 744 OK but 768-1023 tablets unsized; sidebar bell/clock-in 36px; waste dialog 36-38px at 1280.
