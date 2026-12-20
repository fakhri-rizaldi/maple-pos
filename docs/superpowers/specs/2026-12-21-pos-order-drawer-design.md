# POS order summary as a drawer on small screens — design (short)

Approved by the user 2026-12-21 ("gas" on the width split below).

## Intent
On a portrait tablet or phone the POS squeezes the menu next to (744+) or above (<744) an always-open Order Summary. The cashier wants the menu to get the room and taps to feel fast; the order appears when needed, like the guest QR menu.

## Decided
| Width | Layout |
|---|---|
| ≥1280 | Unchanged (side panel, 1440 fidelity untouched). |
| 1024–1279 (landscape tablet) | Side panel stays, narrowed to 340 px so the menu gets more columns. |
| 744–1023 (portrait tablet, iPad mini) | Menu full width. A fixed bottom bar `{n} items · Rp {total} · View order ›` appears once the cart or a loaded bill has lines; tapping it opens the Order Summary in a **drawer from the right**. |
| <744 (phone) | Same as the guest QR menu: fixed bottom bar + Order Summary in a **sheet from the bottom**. |

- Plain items (no options, plain bundles) keep adding with one tap; items with options keep opening the pick sheet.
- A menu card shows a quantity badge (`2×`) for what is in the cart, and a short pulse when tapped (none with reduced motion).

## Calls I made (builder may refine)
- Loading an open bill or a held takeaway, Pay, Send and all existing summary actions open the drawer/sheet automatically on <1024 (replaces today's scroll-into-view on <744).
- The bar shows the new cart plus a loaded bill's unpaid total; hidden when both are empty.
- The drawer/sheet holds the existing `OrderSummary` component as is (one component, no copy); closing it keeps the cart.
- Touch ≥40 px below 1280; nothing off-screen; the bar never covers the last menu row (page bottom padding).
- Reuse the guest QR cart-bar pattern and the existing `PosSheet`/shadcn `Sheet`.

## Non-goals
No change to ordering, payment or money logic; no new data.

## Approaches considered
- Drawer opens on every tap (A): rejected, it covers the menu and slows multi-item orders.
- Collapsible side panel (C): rejected below 1024, too narrow either way.
- Width-split (chosen): matches common POS apps — persistent panel where there is room, bar + drawer where there isn't.
