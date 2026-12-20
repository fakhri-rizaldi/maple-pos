# Menu discounts (scheduled promos) — design

Status: draft for the user's approval (decisions taken in conversation on 2026-12-20).

## Intent
Owners want to run promos on chosen menu items for set dates, days and hours (e.g. "Happy hour 14:00–17:00, Mon–Fri, all of December, iced drinks −20%"), shown to guests on the QR menu and applied automatically at the POS, instead of the cashier typing a discount every time.

## Goals
- **Discounts tab** on the Menu page (third view next to Items and Bundles), Owner only (`menu.discounts` permission, Owner by default; reuse `master.menu` if simpler — builder's call, keep the Roles matrix consistent).
- A discount has: name, type **Rp or %**, value, the **menu items** it covers (multi-select, filter by category), **date range** (from–to, optional end), **days of week**, **time window** (start–end, optional = all day), active switch.
- **Applies at order time** (user decision A): when an item is ordered (POS or QR), the best active discount for that item at that moment is stored on the order line using the existing line discount columns (`discount_type`, `discount_value`, `discount_amount`) plus a reference to the promo (`menu_discount_id`, additive) so reports can tell promo from manual discounts.
- **Overlaps:** if several discounts match, the one giving the **largest rupiah discount** wins; never stacked.
- **Bundles** are never discounted by a promo.
- **No conditions** (no minimum quantity/spend).
- **Display:** POS menu card and guest QR menu show the price struck through, the promo price, and a small promo label (the promo name); the cart/summary shows the line's promo price.
- **Payment:** each promo line's discount field is **prefilled**, marked "Promo". The payment dialog's single **Rp / % toggle now converts** every field (promo and manual) instead of clearing it: Rp → % shows the percentage of that line (up to 2 decimals), % → Rp shows the rupiah amount. The stored rupiah amount stays exact while the cashier doesn't edit the field (no rounding drift).
- **Cashier changes (user decision A):** cashiers with `pos.discount` can change or remove a promo discount; without it the promo field is locked (still shown). Changes are audited as today.
- **Reports:** Sales report shows promo discounts separately from manual discounts (total and per promo).

## Non-goals
- No coupon codes, vouchers, buy-X-get-Y, minimum spend or customer-specific promos.
- No promo on bundles; no bill-level automatic discounts.

## Anti-goals
- A promo must never change a line's price after it was ordered (a promo ending later doesn't touch open bills; a new promo doesn't apply retroactively).
- Guest QR totals and POS/payment totals must agree to the rupiah (same server-stored line discount).

## Approaches
- **Store on the line at order time (chosen):** uses existing line-discount columns, reliable totals, fits decision A.
- Compute at payment from the order time: no storage, but every screen must re-evaluate schedules and totals can disagree. Rejected.

## Decided with the user (2026-12-20)
- Schedules by date/day/hour; shown on the guest QR menu; no conditions.
- Time basis: **order time** (A).
- Payment discount field prefilled; cashier with discount permission may change it (A).
- Rp/% toggle converts values (both promo and manual) instead of clearing them.

## Calls I made (correct me)
- Largest rupiah discount wins on overlap; no stacking; bundles excluded.
- % shown with up to 2 decimals after conversion; manual % entry stays 1–100.
- Times use the outlet timezone (Asia/Jakarta) and the business day rule already in the app for "days of week" (a 01:00 order after midnight belongs to the previous business day? → no: promos use the wall-clock day and time, since happy hours are clock-based).
- Owner-only management.

## Left to the builder
- Table names, the promo label styling, the editor layout, migration shape (additive), how the Sales report section looks (follow existing report cards).
