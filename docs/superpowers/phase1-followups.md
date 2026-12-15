# Phase 1 follow-ups (from task reviews and the final whole-branch review)

Phase 1 merged state: 228/228 tests (incl. browser), tsc and build clean. Final review: no Critical findings.

## Open questions for the client / owner
- QR order domain (placeholder `order.themaple.id`).
- May Dapur post Goods Receipts directly, or only save drafts for the Owner to post?
- Do cashier/kitchen shifts rotate weekly (decides whether a Staff Schedule module is needed)?
- Language of the Gemini narrative in Insights (Phase 4): UI is English, Insights copy was designed in Indonesian.
- Dashboard revenue is now limited to `reports.sales` (Owner by default) — confirm or tick it for Kasir in User Access.

## Phase 2 candidates (deferred minors)
- CI on GitHub (Postgres service + Playwright) and dependabot.
- Build pulls Poppins from Bunny at build time (needs network); consider self-hosting fonts.
- Sidebar: the breakpoint `setOpen` writes the sidebar cookie and can override a manual toggle.
- Tests: unknown role (422) by a non-Owner; negative option adjustments; inactive choices; refunded / previous-day takeaways; transaction-throw photo cleanup.
- Goods receipt: same idempotency key on two receipts returns 500 (make it 409); base-unit change check not row-locked; `price_change_pct` stale after a pack-size edit; validate-before-`ensureDraft` order.
- Menu: recipe qty validation max larger than `decimal(10,3)` (500 instead of 422).
- Kitchen: `late=true` on ready orders; an all-voided order shows an empty ticket.
- Receipt: tax row has no rate (payment does not store the rate used); takeaway status read from `orders->first()`.
- POS on tablet portrait (768): Order Summary sits below the menu — consider a sticky bottom cart.
- Ingredients table at 768 scrolls without a visual hint.
- Inertia 404 JSON includes the model class name; use a generic message when not in debug.
- Docker: `chown -R storage` on every start; Reverb server-side publishing goes through the public host.
- Idempotency semantics differ per action (order/payment 409, goods receipt 500, shift returns the existing shift) — document and align.

## Design elements not yet built (all must ship eventually — user decision 2026-12-13)

Source: design fidelity branch (masks in `docs/design/1x/manifest.json`, hidden elements in `.superpowers/sdd/2026-12-13-design-fidelity/`). Every element below is hidden or masked today. Phase = roadmap §11 of `specs/2026-12-12-maple-pos-phase1-design.md`. Anything the roadmap does not cover is marked "proposed — needs owner decision".

### Phase 2 · Stock control (in roadmap)
| Element (screen) | Note |
|---|---|
| Stock Opname nav item, header button (Ingredients), "Adjust in Stock Opname" link (Edit ingredient) | roadmap: Stock Opname |
| Parameters nav item | roadmap: Parameters page |
| Goods Receipt "Suggested to buy" card (360px spacer kept) | roadmap |
| Ingredient "Buy every" field | feeds Suggested to buy |
| Supplier "Send list on WhatsApp" button | uses the Suggested to buy list |
| Supplier "Payment due" summary card | roadmap: supplier payment terms |
| Stock History: Spoiled waste and Opname adjustment rows (today: waste_void only) | roadmap: waste logging + Opname |

### Phase 3 · Reports and staff (in roadmap)
| Element (screen) | Note |
|---|---|
| Order History nav item; Dashboard Recent Orders "See All" | roadmap |
| POS Incoming panel Accepted / Rejected tabs; Ready panel "Served ... Undo" card (served history) | needs Order History data |
| Shift Logs, Reports group (nav) | roadmap |
| Dashboard "New Customers" column; Customers nav item | roadmap: Customers |
| Dashboard Today's Overview period picker | roadmap: Sales Report |
| Stock History "Export" button | Reports/export |
| Ingredient cost change over the last 30 days ("up 12%", "Last 30 days +3%") | average-cost history, fits Reports |
| Header notification bell (every screen) | roadmap: bell + matrix |
| Users: phone, last sign-in, "On shift now" card, default shift, effective from, days off | roadmap: Attendance (+ change shift) |
| Users: upload photo, header avatar photo (all screens) | staff profile; proposed — needs owner decision (roadmap only says Attendance) |
| Users: "choose own PIN at next sign in", PIN "last changed", "since" date for inactive users | staff management; proposed — needs owner decision |
| Settings: App name / Short name, Mark logo, WhatsApp, Opening hours | roadmap: full Settings |
| Settings sections Kitchen, Queue, Notifications, Insights (shown in the design list, hidden today) | roadmap: full Settings (Insights part with Phase 4) |
| Login "Forgot PIN?" link | proposed — needs owner decision (today the Owner resets PINs; self-service needs a recovery rule) |

### Phase 4 · Smart and extras (in roadmap)
| Element (screen) | Note |
|---|---|
| Dashboard hero banner dots (slides) | roadmap: dashboard banner |
| Insights nav item and its Settings section | roadmap: Insights & Forecast |
| POS QRIS and Debit payment tiles | roadmap: QRIS gateway (manual recording is proposed earlier, see Phase 1.5) |
| Settings: Test print, printer status/connection, printing toggles, receipt content checks | roadmap: QZ Tray |
| Bundles (not in Phase 1 screens) | roadmap |

### Not covered by the original roadmap (rows marked **decided** were placed by the owner on 2026-12-15; the rest are still proposed)
| Element (screen) | Proposed placement |
|---|---|
| POS guest split (split by item per guest, "Pay Guest N", all-paid summary; 3 skipped fidelity keys) and "Split equally" tab | **Decided: Phase 3** (with Order History; needs a guest model and a changed post-payment flow) |
| Takeaway "Paid" pickup-number dialog on /pos after payment (1 skipped key; today it redirects to the receipt page) | **Decided: Phase 2** (was proposed for 1.5; payment flow change, same work as manual QRIS/Debit) |
| POS product card favourite heart and rating row | **Decided: Phase 4** (needs Customers and feedback data) |
| POS category tile images | Phase 2 (menu management extension) |
| Ready toast "Mark served" action (dropped; use the Ready panel) | Phase 1.5 |
| Menu row "more" (...) menu; "Delete item" (items cannot be deleted, only deactivated); Ingredient "Delete" (app deactivates) | **Decided: Phase 3** (needs Order History so deletion rules are clear) |
| Goods Receipt "Photo of note" button; totals "Discount" row | Phase 2 |
| Role descriptions (list cards and Add role field) | Phase 3 (with staff management) |
| Tables: "Manage areas", "Download PNG / PDF", "Add Wi-Fi name and password" | Phase 3 (Wi-Fi with full Settings), Download PNG/PDF Phase 4 |
| Nav item "Order TV Display" (design has it as its own item; the app TV is at /queue) | Phase 3 |

### Privacy decision for Tony (CEO)
- Queue TV: the design shows dine-in orders and guest names ("Dine in · Table 4", "Takeaway · Dimas") on a public screen. The app shows takeaway pickup numbers only, on purpose. Showing names on a screen customers can read is a privacy call; needs Tony's decision before any controller change.

### Proposed Phase 1.5 · operational readiness (NOT decided)
Gaps that stop a cafe from running a full day on Phase 1 alone. Proposal only, for the owner:
- Manual QRIS / Debit recording (cashier picks the method and notes the reference; no gateway). Also removes the hard-coded Cash-only payment dialog.
- Order History page with receipt reprint and refund (PIN-approved).
- Daily sales report (totals by method and by hour, for the business day).
- Shift close cash recap (expected vs counted cash).
These pull the smallest useful slices from Phase 3 forward; Phase 3 would then extend them.

## Phase 2 follow-ups
Deferred at the Phase 2 final review (none block the demo):
- Menu category: icon, "Shown in" and drag-to-reorder are not built.
- Packaging is not wired to the purchase-unit form.
- Void and refund reasons are still free text (not Parameters lists).
- Payment terms have no explicit "days" field; days are read from the term name ("Transfer" without a number means 0 days).
- "Print list" on Suggested to buy prints the whole page.
- Goods receipt photo of the note has no remove-only action.
- The Log waste dialog has no browser test.
- pos-split-* fidelity keys (skipped) lost their category masks; menu photo upload has no browser test.
- Hosting move (after all phases, on its own branch from development): Render + office GitLab + Cloudflare R2.
