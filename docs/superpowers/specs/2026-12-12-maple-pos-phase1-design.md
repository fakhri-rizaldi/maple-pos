# Maple POS · Phase 1 design: "The cafe can sell"

Date: 2026-12-12 · Owner/developer: the user (solo) · Status: draft for approval (builder check done)

## 1. Intent

Build the real POS for **The Maple Board Game Cafe** (one outlet), from the finished FigCraft design
"Maple Design System" (pages 10–33) and the decisions in
`~/Project/maple-design-system-work/BACKLOG.md`. There is no deadline, but the client wants it **as soon as
possible**, so the work is split into phases and Phase 1 is the smallest app the cafe can run a day on:
take orders (cashier and table QR), cook them, serve them, take cash, print a receipt, close the shift,
and **deduct ingredient stock automatically** from recipes.

The developer is the user, working alone; the code must be small, plain and easy to maintain
(ponytail style: least code that fully works, no speculative abstraction).

## 2. Goals (Phase 1)

1. Staff sign in with **username + 6-digit PIN**; account locks after 5 wrong PINs; Owner resets PINs.
2. **RBAC** with spatie/laravel-permission: roles Owner (all, locked), Kasir, Dapur; the 35 permission keys
   listed in BACKLOG ("User Access (RBAC) … final 2026-12-12") seeded exactly, Phase 1 enforces the ones its
   screens use. Owner can tick/untick permissions per role (User Access page, simple version).
3. **Menu**: categories (ordered), items (photo, price, description, available, show in QR menu, allow
   kitchen notes), recipe per item (ingredients + qty in a convertible unit). **Option groups** per item
   (user, 2026-12-12): required single choice (Temperature: Hot / Iced, Size) or optional multiple choice
   (Extras); each option has a **price delta** and **recipe adjustments** (e.g. extra cheese +1 cheddar slice,
   Large +100 ml milk) so stock stays exact; an option whose ingredients are out is disabled. Plus a
   free-text **note per order line** ("no onion") shown on the kitchen ticket. Same shape will be reused by
   bundle choice groups in Phase 4.
4. **Stock**: units of measure with conversion to base units (g, ml, pcs); ingredients (base unit, purchase
   units with pack size, weighted average cost, yield %, min stock, main supplier); simple Suppliers list;
   **Goods Receipt** (record a delivery in purchase units → adds stock in base units, updates weighted average
   cost); **Stock History** ledger (read only); **automatic deduction** by recipe; menu item becomes
   **sold out automatically** when any recipe ingredient cannot cover one portion.
5. **Tables** with area and seats, one **QR code per table** (random token, regenerate, printable A6 tent).
6. **Dine-in by table QR**: guest scans → mobile menu (no login) → enters name (required) and phone
   (optional) → sends order → cashier **Accepts** it (or rejects with a reason) → kitchen. A table has **one
   open bill** that collects all its orders; paid at the end. First order on a table without an open bill is
   flagged "New table". Cashier can also take a dine-in order at the POS for a table.
7. **Takeaway** at the cashier: paid first, gets a pickup number (T-001… per day), then goes to the kitchen.
8. **Kitchen Display** (tablet, Dapur): columns Pending → Cooking → Ready, realtime, sound on new order,
   ticket turns red after the late limit (12 min, setting). **Ready to serve** list for the cashier
   (Served / Picked up). **Order TV display** (queue monitor) showing takeaway pickup numbers.
9. **Payment, cash only**: amount received, change, quick amounts; **split bill by item** (user): guests pick
   their own lines and pay their part, the bill stays Open until every line is paid (one bill, many payments;
   equal split is later); **discount field per item and one for the
   whole bill** (percent or amount, max 100% / never below Rp 0, validated in frontend AND backend); order of
   calculation: item discounts → subtotal → bill discount → tax on the discounted amount → rounding to Rp 100.
   Tax rate and rounding are settings. Payment methods are data (Cash active; QRIS/Debit present but inactive).
10. **Receipt** printed through the browser (80 mm layout from the design, 58 mm option).
11. **Shift**: open with opening cash, close with counted cash → expected vs counted, difference, reason
    when it does not balance. Sales and cash belong to the open shift.
12. **Void**: while Pending, cashier voids with a reason (stock returned); after Cooking, needs the PIN of a
    user holding "Approve void" (stock stays deducted, logged as Waste (void)).
13. **Realtime** via Laravel Reverb + Echo for: new QR order (cashier), order status (kitchen ↔ cashier),
    ready to serve, sold out.

## 3. Non-goals (later phases, see §11)

QRIS / payment gateway, refunds after payment, Order History / Shift Logs / Sales Report / Attendance pages,
Stock Opname, waste logging screen, Customers page, Parameters page beyond what Phase 1 needs (seeded
data, edited later), Settings beyond a minimal outlet + tax + printer page, Insights + Gemini, bundles,
dashboard banner, notification bell/matrix (Phase 1 only has the realtime popups above), QZ Tray,
multi-outlet.

## 4. Anti-goals (would make it a failure even if it "works")

- The cashier is slowed down: an order at the cashier must take a few taps; Accept must be one tap.
- Stock or money numbers that can drift: every stock change goes through one ledger service; totals are
  computed on the server, never trusted from the browser.
- A guest can see or change another table's bill, or order to a table by guessing a URL.
- Offline mode, offline sync or "works without internet" — explicitly out of scope (see §8 risk).
- Over-engineering: no repository layer, no DTO libraries, no microservices, no extra packages for a few lines.

## 5. Constraints and decided "how"

| Area | Decision (who) |
|---|---|
| Stack | Laravel 12 (PHP 8.4) + Inertia + React + TypeScript, **shadcn/ui** (user) |
| Start point | Official Laravel React starter kit (Tailwind v4, shadcn in `resources/js/components/ui`) (user, approach A) |
| UI | Copy Maple tokens (colours, radius, Poppins, shadows) and the needed components from `~/Project/maple-design-system` into the app; the UI kit is a visual reference, not a dependency (user, approach A) |
| Language | **English** for UI text and code (identifiers, comments, commits) (user) |
| Database | PostgreSQL (my call: matches Dokploy container use and the klinik-emr setup) |
| Auth | Username + PIN (hashed), no email login; session auth; Kitchen tablet and TV display use a signed-in Dapur account / a display token (my call) |
| Permissions | spatie/laravel-permission; checks via policies/middleware on the server; UI hides what the user cannot do |
| Realtime | Laravel Reverb + Echo (private channels per role; public channel only for the TV display numbers) |
| Payments | Cash only in Phase 1 (user) |
| Printing | Browser print of an HTML receipt (80/58 mm); QZ Tray later (user) |
| Hosting | GitHub private repo → **Dokploy** on the user's home server with own domain; Docker services: web (PHP-FPM + Nginx), reverb, queue worker, scheduler, postgres (user + my call on the split) |
| Local dev | Laravel Herd + Postgres in Docker (my call) |
| Tests | Pest; feature tests for money, stock and permissions; **browser (E2E) tests with Pest 4 browser testing (Playwright under the hood)**, one runner `php artisan test` (user asked for Playwright; Pest browser is my call) |
| Code style | ponytail skill during implementation (user) |

## 6. Security, idempotency and validation

**Security**
- PIN hashed (bcrypt/argon), login rate-limited, lock after 5 wrong PINs; sessions with CSRF (Laravel default).
- **Every route authorizes on the server** (Spatie permissions via policies/middleware); hiding buttons in the
  UI is comfort, not protection. Feature tests prove a Kasir/Dapur cannot reach Owner routes.
- Guest QR: random table token (regenerable), guest can only read the menu and add orders to **its own
  table's open bill**, never other tables or guest data; rate limit per token/IP; every QR order needs Accept.
- Upload validation (type, size) for photos and logos; secrets only in `.env`; Reverb private channels per role,
  TV display channel shows pickup numbers only.
- Audit log for void, approver PIN use, permission changes, PIN reset, goods receipt post, shift close.

**Idempotency**
- Money and stock actions (send QR order, accept, pay, void, post goods receipt, open/close shift) carry an
  **idempotency key** from the frontend; a repeated request returns the first result instead of acting twice.
- Each runs in a **DB transaction with row locks** (`lockForUpdate`) on the bill/order/ingredient rows it
  changes; unique constraints back the rules (one open bill per table, pickup number unique per business day,
  one open shift per outlet).
- Frontend disables the button on submit as an extra layer only.

**Validation**
- The backend (FormRequest) is the source of truth: prices, option deltas and totals come from the database,
  never from the browser; discount ≤ 100% / ≤ the line or bill; qty > 0; required option groups chosen.
- The frontend mirrors the same limits (input min/max, disabled submit) for fast feedback and shows server
  errors on the field.

**Process** (execution): each task is reviewed by a reviewer subagent with these points on its checklist; TDD
for money, stock and permission logic; ponytail for code size (it never cuts validation or security); at the
end of the phase a full security review (`security-review` / Claude Security scan) and `verification-before-
completion` before deploy.

## 7. Devices, responsive layout and E2E tests

Phones are for **guests only**; staff use tablets and PCs/laptops (user, 2026-12-12).

| Who | Target devices | Screens |
|---|---|---|
| Guest | **Phone first** (390 px), tablet | QR menu, options, cart (bottom sheet), send order, order status, view bill |
| Kasir | **Tablet landscape + portrait, PC/laptop** | Login, POS, incoming orders, ready to serve, payment + split bill, shift |
| Dapur | **Tablet landscape** (portrait = one scrolling column) | Kitchen Display, Goods Receipt |
| Owner | **PC/laptop**, tablet | Dashboard, menu, stock, ingredients, suppliers, users, tables, user access, settings |
| TV | 1920 × 1080 landscape | Queue monitor (pickup numbers) |

- Sidebar uses the design's three modes: Expanded (desktop ≥ 1280), Collapsed icons (tablet 768–1279), Mobile
  sheet (< 768).
- Staff screens are **not optimised for phones** (no phone-specific layouts), but must not break there: tables
  scroll horizontally, sidebar becomes the sheet.
- Receipt: fixed 58 / 80 mm print layout.

**E2E flows** (Pest browser tests): (1) dine-in: guest QR order with an option → Accept → Cooking → Ready →
Served → split bill by item → cash → receipt; (2) takeaway: pay → T-001 on TV → Ready → Picked up; (3) void
while Pending (stock back) and after Cooking with approver PIN (waste); (4) security: Kasir/Dapur blocked
from Owner pages, guest cannot open another table's bill, double-clicking Pay records one payment;
(5) screenshots of main screens at tablet 1024 and 768 and desktop 1440, guest pages at phone 390.

## 8. Risks

- **Internet dependency**: the POS stops if the cafe or the home server loses internet. Mitigation: mobile
  hotspot at the cafe, daily automatic database backup (Dokploy), simple status page. Offline mode is out of scope.
- **Home server uptime / power**: same mitigation; keep the deploy reproducible from GitHub.
- **Guest QR abuse**: random table tokens, rate limit on guest orders, cashier must Accept every QR order.

## 9. Key rules (from BACKLOG, restated for Phase 1)

- **Stock moment**: deducted when the order reaches the kitchen (status Pending): on cashier Accept for dine-in
  QR orders and cashier dine-in orders, on payment for takeaway.
- **Void**: Pending → cashier + reason, stock returned (ledger "Return (void)"). Cooking or later → approver
  PIN (permission Approve void) + reason, stock not returned, ledger "Waste (void)".
- **Sold out**: computed from stock after every stock change; a sold-out item cannot be added in POS or QR menu.
  Stock may go negative only if an order was already accepted (race); it shows as a warning, never blocks
  the kitchen.
- **Weighted average cost** on goods receipt: (stock value + purchase value) ÷ (stock qty + purchase qty);
  recipe cost uses average cost ÷ yield.
- **Order statuses** (fixed enum): Waiting (QR, not accepted) → Pending → Cooking → Ready → Served / Picked up;
  plus Rejected, Voided. Bill statuses: Open → Paid.
- **Pickup numbers** T-001… reset daily; order numbers #MK + sequence.
- **Money** stored as integer rupiah. Menu prices **exclude tax**: subtotal + tax (10%, setting) → rounding to
  the **nearest Rp 100** (setting); service charge 0 in Phase 1 (setting exists).
- **Kitchen status is per order** (one ticket); **void is per order line** (a line can be voided alone).
- **Shift** (my call): one open cash shift per outlet (one drawer), opened by a cashier; other cashiers can
  sell during it; a payment belongs to the shift open **at payment time**; no payment without an open shift
  (QR orders can still arrive and be accepted).
- **Business day** (my call): changes at **04:00 Asia/Jakarta** (setting), so late nights count to the same day;
  used for pickup numbers T-001…, order numbering and every "today".
- **Paid takeaway cancelled** (my call): allowed while still Pending with the PIN of a user holding
  "Approve refund"; cash out is recorded in the open shift (expected cash goes down) and stock is returned.

## 10. Screens in Phase 1 (design pages to follow)

Login (10), POS Menu incl. takeaway, incoming QR orders, open bills, ready to serve (13), Menu List +
Recipe tab (14), Kitchen Display (15), Queue Monitor / Order TV (11), Master Ingredients (21, without the
opname link), Goods Receipt (28, without "Suggested to buy"), Suppliers (29, list + form), Stock History
(27), Tables + QR print (25), Users (23, list/edit/reset PIN; default shift fields hidden until Attendance),
User Access (22), minimal Settings (31: outlet name/logo/address, tax %, rounding, printer paper width),
Payment with discount fields (33), shift open/close (dashboard shift control, page 12), Dashboard (12,
today's numbers only), guest QR mobile pages (**not designed** — build with the same design system: menu by
category, item detail, cart, name/phone, sent / status screen).

## 11. Later phases (for orientation only, each gets its own design pass)

- **Phase 2 · Stock control**: Stock Opname (blind count + approval), waste logging, Parameters page,
  Goods Receipt "Suggested to buy", supplier payment terms, takeaway pickup-number dialog after payment
  (decided 2026-12-15).
- **Phase 1.5 · Operational readiness** (done 2026-12-15): Order History, Shift Logs, Sales Report, demo history.
  QRIS/Debit manual recording deferred (cash only for now).
- **Phase 3 · Reports and staff**: Order History (+ refund with PIN), Shift Logs, Sales Report, Attendance
  (+ change shift), Customers (+ remove personal data), full Settings, notification bell + matrix,
  guest split bill (per guest + split equally) and menu item delete (decided 2026-12-15).
  Order History, Shift Logs and Sales Report were pulled forward into Phase 1.5.
- **Phase 4 · Smart and extras**: Insights & Forecast (+ Gemini, INSIGHTS-FORMULAS.md), bundles, dashboard
  banner, QZ Tray, QRIS gateway, menu favourites and ratings (decided 2026-12-15).

## 12. Approaches considered

| | Approach | Trade-off | Picked |
|---|---|---|---|
| A | One Laravel + Inertia React app from the official starter kit; copy Maple tokens/components into it; cashier, kitchen, TV and guest QR are layouts in the same app | Fastest for one developer, one repo, one Docker image; components duplicated from the UI kit | **Yes** (user) — speed, single deploy |
| B | Same, but consume the UI kit as an npm package | One component source; kit is behind the design and its monorepo build slows every fix | No |
| C | Laravel API + separate React SPA | Double work (API, auth, routing twice) | No |

## 13. Left to the builder

Table and column names, migrations, controller/route layout, which shadcn components to add, exact folder
structure, Dockerfile details, seed data (use the design's sample menu, ingredients and tables), and the
guest QR mobile layout (within the design system).
