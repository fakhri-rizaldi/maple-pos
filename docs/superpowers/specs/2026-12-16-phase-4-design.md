# Phase 4 · Smart and extras: design

The owner asked on 2026-12-16 to run Phase 4 with subagents. Rules come from `~/Project/maple-design-system-work/BACKLOG.md` (Insights 84-104, Bundles 145-151) and `INSIGHTS-FORMULAS.md` (binding for every formula, parameter and limit). Items marked **default** were not decided by the owner; they are builder calls, easy to change.

## Goals
1. **Bundles**: fixed items + choice groups at one price, sold on the POS and the QR menu.
2. **Dashboard banner**: up to 6 slides managed in Settings.
3. **Insights & Forecast**: weekly figures and forecasts computed by Maple, sentences by Gemini with a template fallback.
4. **Favourites and ratings** on the POS product card.
5. **Printing extras**: receipt content checks, kitchen ticket, table QR as PNG.
6. **New login page**: the owner finds the current one unattractive (2026-12-16) and picks one of three directions.

## Non-goals
QRIS gateway and Debit ("Coming soon", owner decision). Event Calendar and the daily insights job (not confirmed; the event factor is 1). "Ask AI". The Render move. Discount rules are already built.

## Rules
### Bundles
- Permission `master.bundles`. Menu List gets the Items / Bundles tabs; the form is the design's side sheet (page 33).
- Bundle: name, photo, price, fixed items (item × qty), choice groups (name, pick N, options with an upcharge), days, hours (all day or from-to), optional dates, shown on POS / QR / banner, active.
- Selling a bundle writes ordinary `order_lines`, one per unit inside it, with `bundle_id`, `bundle_name` and a shared `bundle_group` uuid. The bundle price plus upcharges is shared over the units in proportion to their normal prices (largest remainder), so the lines add up to the exact bundle price. Kitchen, stock, payment, split, tax and reports keep working on lines.
- The client sends only the bundle id, the picks and the quantity. The server prices it and checks availability (day, hour, date, active, channel) again.
- Items with a required option group: the option is chosen in the bundle sheet (**default**); its price delta is added to the bundle price.
- Sold out when a fixed item, or so many options of a group that N cannot be picked, is sold out.
- A bundle is voided as a whole: voiding one of its lines voids its unpaid group (**default**); refused when part of the group is paid.
- POS, order cards, bills, receipt and ESC/POS show the bundle name with its items under it. The sales report counts bundle sales and the items inside.
- A bundle in an order history is deactivated, never deleted.

### Banner
- Permission `settings.banner`, Settings section "Dashboard banner" (page 31). Up to 6 slides: image, title, text, button label + target (POS, a category, Bundles, none), shown always or from-until, order, active. Rotate automatically, pause on hover, interval.
- Without slides the dashboard keeps today's "Good Food, Good Mood!" banner. Reduced motion stops the rotation. Targets are a fixed list, never a free URL.

- Five ready graphics (made for this phase, `~/Project/maple-pos-design/phase-4/banners/`) ship with the app; a slide uses one of them or an uploaded image. Text is always drawn by the app.

### Login
- Replaces the old design reference: the owner's pick becomes the new reference. Every function stays (username, 6 PIN cells, Remember this device, errors, lockout text).

### Insights
- Page Reports › Insights & Forecast (`reports.insights`), button Refresh (`reports.insights_refresh`), Settings › Insights with the parameters of §13 (`settings.outlet` unless a `settings.insights` key exists).
- The app is in English, so labels and sentences are English (**default**; the design's copy is Indonesian).
- Net sales here = subtotal − discounts, without tax and service (formulas §3). The Sales Report's Net includes tax, so the page says "before tax".
- Staffing compares with `user_schedules` (built in 3b).
- Tables `insight_runs`, `insight_forecasts`, `insight_cards` (§14). The page reads the last successful run.
- Weekly job Monday 05:00 Asia/Jakarta, on the queue, one at a time. Refresh runs the same job.
- Gemini: key only in `.env` (`GEMINI_API_KEY`), server side only. Payload and validation exactly as §11: never rupiah, prices, cost, guest or staff names. No key = templates, no error.
- "Weekly insights ready" notification (moved here from 3b).

### Favourites and ratings
- Heart (approved 2026-12-16): each staff member's own favourites; a "Favourites" tile comes first when there is at least one.
- Ratings (approved 2026-12-16): after a bill is paid, its guest can rate each item 1-5 with an optional comment (200 characters), once per bill, on a page behind an unguessable token. Opened from the QR order status page and the receipt's "QR for feedback". The POS card shows average and count from 3 ratings up. No phone or name is asked. Ratings never show on the guest's QR menu.
- Menu List shows the rating; comments are listed for `master.menu` users.

### Printing extras
- Receipt content checks (outlet settings): Logo, Address, Phone and Instagram, Cashier name, Table and guest name, Tax breakdown (on), Wi-Fi, QR for feedback (off). They drive the paper, the preview and ESC/POS. QR codes print with the printer's own QR command; the logo still does not print through QZ Tray.
- Kitchen ticket when an order is accepted: an option of this device, off by default, QZ Tray only.
- Tables: Download PNG of one tent.

## Constraints
- Not merged to `development` before the demo of 2026-12-17, and only with the owner's OK.
- Money stays integer. All stock changes go through `StockLedger`. Business day = `BusinessDay`.
- New permissions need a migration for databases that already exist, as `2026_12_17_000012_grant_reports_dashboard.php` does.
- Fidelity ≤ 1%, and the screenshots are looked at: no invisible gaps.

## Approaches
| | Approach | Picked |
|---|---|---|
| A | A bundle becomes ordinary order lines with shared prices | **Yes**: stock, kitchen, split, tax and reports need no second path |
| B | A bundle is one order line with children | No: every screen and service would learn a new line type |
| C | Insights computed on each page view | No: past forecasts must be stored to measure accuracy |
