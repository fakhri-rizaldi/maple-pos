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
