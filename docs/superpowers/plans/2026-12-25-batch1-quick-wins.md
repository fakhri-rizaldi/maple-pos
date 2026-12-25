# Revisions Batch 1 (Quick Wins) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the six small revisions of 25 Dec: KDS notes under their line, three clearly pressable POS buttons with counts inside, red "Below zero" stock, a queue TV that follows opening hours, a "New phone" flag on incoming QR orders, and notes on ordered lines and receipts.

**Architecture:** Mostly front-end changes in existing components; three small server additions (a `new_phone` flag on incoming cards, `note` on receipt lines, an `open` block on the queue page). There are no migrations and no new dependencies.

**Tech Stack:** Laravel 12, Inertia React/TS, Tailwind v4, Pest 4 (+ browser).

**Spec:** `docs/revisi/2026-12-25-revisi.md` (Batch 1: R2, R3d, R4, R10, R13, R17).

## Global Constraints

- UI copy in English, exactly as quoted below. Repo docs in English, except `docs/revisi/*`.
- Every UI change is checked at 375, 744–800, 1024 and 1440, with no horizontal scroll and touch targets ≥ 40px below 1280.
- Fidelity tests stay ≤ 1% with no new masks. A revised element the FigCraft design does not draw is put back to the design's markup, or hidden in its test, with a one-line reason. FigCraft is not changed.
- Tests run serially: `php -d memory_limit=2G vendor/bin/pest <paths>`. Run `npx vite build` before browser tests. Never run two pest processes at once.
- No AI attribution in commits.

## Review Focus

- A bill whose first QR order came from phone A gets a second order from phone A. That second order must not show "New phone" (Task 4 test).
- An order line with both options and a note: the receipt shows options, then the note. A line without a note shows no empty "Note:" (Task 5 test).
- A queue TV left open across closing time: the screen flips to the closed view on its next refresh, while orders still Ready stay listed until picked up (Task 3 test).
- An open-across-midnight outlet (opens 16:00, closes 02:00): at 01:00 the TV is open, and its footer reads "Open today 16:00 – 02:00" (Task 3 test).
- POS at 744 and 800 px: the three buttons with their chips keep one row and the 40px touch height (Task 2 test).

---

### Task 1: KDS notes under their line (R4)

**Files:**
- Modify: `resources/js/components/maple/kitchen-ticket.tsx` (lines ~42 and ~71: remove the separate `notes` block, render each line's note under it)
- Test: `tests/Browser/TabletKitchenTest.php` (append)

**Interfaces:** none. The printed ticket (`resources/js/lib/escpos.ts` `kitchenTicketCommands`) already prints `NOTE:` under each line, so it is unchanged.

- [ ] **Step 1: Write the failing test** `it('shows each note under its own line')`: place one order with "Cheese Burger" (note "no onion") and "French Fries" (no note), plus a second Cheese Burger line with note "extra spicy". Visit `/kitchen` at 1024×768. Assert the element following the first "Cheese Burger" row contains "no onion", the second Burger row is followed by "extra spicy", "French Fries" is followed by no note, and no note element sits after the last line.
- [ ] **Step 2: Run** `npx vite build && php -d memory_limit=2G vendor/bin/pest tests/Browser/TabletKitchenTest.php`. Expected: FAIL (the notes are grouped at the bottom).
- [ ] **Step 3: Implement.** Render the note right under its line row, keeping today's style (`bg-warning-soft`, `EditIcon`, `text-warning`), indented to the item name (`ml-` matching the qty column). Bundle child lines show their own note under them.
- [ ] **Step 4: Run** the test and `tests/Browser/Fidelity/KitchenFidelityTest.php` (if present) and `tests/Browser/KitchenTakeawayTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `fix(kds): each note sits under its own line`.

### Task 2: POS toolbar buttons with counts inside (R2)

**Files:**
- Modify: `resources/js/pages/pos/index.tsx` (toolbar, ~lines 174-191)
- Modify: `tests/Browser/Support/Fidelity.php` (put the design's toolbar back for comparison)
- Test: `tests/Browser/TabletPosTest.php` (append)

**Interfaces:**
- Produces: the toolbar root carries `data-pos-toolbar`. Each button keeps its accessible name starting with "Open bills" / "Ready" / "Incoming" (existing tests click `button:has-text("Incoming")`). The count chip sits inside the button with `aria-label` "{n} open bills" / "{n} ready" / "{n} incoming".

- [ ] **Step 1: Write the failing test** `it('puts each count inside its button, all three alike and pressable')` at 744×1024, 800×1280, 1024×768 and 1440×900, with 2 open bills, 1 ready and 3 incoming seeded:
  - each button contains its chip (`button:has-text("Open bills") [aria-label="2 open bills"]` and likewise for the others);
  - the three buttons share one `className` set for variant (none uses the primary fill);
  - their tops are equal (one row);
  - below 1280 each is ≥ 40px tall;
  - no horizontal scroll.
- [ ] **Step 2: Run** `npx vite build && php -d memory_limit=2G vendor/bin/pest tests/Browser/TabletPosTest.php --filter "count inside"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - All three buttons use `variant="outline"`, with a stronger border (`border-strong` token, else `border-foreground/25`), `shadow-e1`, a hover background, and `active:translate-y-px`.
  - The chip is a `Badge appearance="solid" size="sm"` inside the button, right-aligned: tone `info` / `success` / `danger`.
  - The Incoming chip gets `motion-safe:animate-pulse` while `incoming.length > 0`.
  - The Open bills chip is hidden at 0, as today.
  - Remove the `corner` absolute badges.
- [ ] **Step 4: Fidelity.** Before changing the JSX, copy the rendered toolbar `outerHTML` from a POS fidelity page into a constant in `Fidelity.php`. In `assertMatches`, swap `[data-pos-toolbar]`'s innerHTML for it when present, with the comment `// R2 (25 Dec): toolbar revised for clarity; FigCraft keeps the old design`.
  - Run `tests/Browser/Fidelity/PosFidelityTest.php` and `tests/Browser/NotificationsTest.php`. Expected: PASS ≤ 1%.
- [ ] **Step 5: Run** Step 1's test and `tests/Browser/TabletPosTest.php` in full. Expected: PASS.
- [ ] **Step 6: Commit** `feat(pos): counts inside Open bills/Ready/Incoming, one clear button style`.

### Task 3: Queue TV follows opening hours (R17)

**Files:**
- Modify: `app/Http/Controllers/QueueController.php`
- Modify: `resources/js/pages/queue/index.tsx`
- Modify: `resources/js/pages/settings/index.tsx` (queue display section, near `queueUrl` ~line 167)
- Test: `tests/Feature/QueueDisplayTest.php` (create, or append to the existing queue feature test if one exists), `tests/Browser/QueueDisplayTest.php` (append or create)

**Interfaces:**
- Produces: a page prop `open: { now: bool, today: string|null, next: string|null }`. `today` is "10:00 – 22:00" when today is an open day, else null. `next` is `OpeningHours::nextOpening()` (e.g. "tomorrow 10:00").
- When `open.now` is false, `preparing` is `[]` and `just_ready` is null, while `ready` still lists the orders that are Ready.

- [ ] **Step 1: Write the failing feature tests:**
  - `it('shows orders during opening hours only, but keeps ready ones until picked up')`: opens 10:00, closes 22:00, all days.
    - At 12:00 one pending order and one ready → `preparing` count 1, `ready` count 1, `open` = `['now' => true, 'today' => '10:00 – 22:00', 'next' => …]`.
    - At 23:00 → `open.now` false, `preparing` `[]`, `ready` still count 1, `open.next` "tomorrow 10:00".
  - `it('is open after midnight for an outlet that closes late')`: opens 16:00, closes 02:00. At 01:00 → `open.now` true, `open.today` "16:00 – 02:00".
  - `it('says when a closed day opens again')`: open days Mon–Sat; on Sunday 12:00 → `open.now` false, `open.next` "Mon 10:00".
  - Run each with the valid `?token=`; the wrong token still gives 404.
- [ ] **Step 2: Run** `php -d memory_limit=2G vendor/bin/pest tests/Feature/QueueDisplayTest.php`. Expected: FAIL (no `open` prop).
- [ ] **Step 3: Implement** the controller with `OpeningHours::isOpen()` and `nextOpening()`. For `today`, read the `opens`/`closes` settings and pass null when today (business-day aware for after-midnight) is not an open day.
- [ ] **Step 4: Front end.**
  - Open: today's view plus a footer line `Open today {today}`.
  - Closed: logo, `We're closed`, and `Opens at {next}` (with `{next}` "tomorrow 10:00" this reads "Opens at tomorrow 10:00"; render as `Opens {next}` when `next` starts with a word, i.e. "Opens tomorrow 10:00" / "Opens Mon 10:00", else `Opens at 10:00`).
  - Closed with Ready orders left: show the Ready column only, under a small "We're closed" header.
  - Settings, under the queue link, adds the text: "The TV shows orders during opening hours only (Settings → Opening hours). Outside them it shows that you're closed and when you open. The link stays the same; Regenerate it if it was shared by mistake."
- [ ] **Step 5: Browser test** `it('shows the closed screen outside opening hours')` at 1920×1080: travel to 23:00 → sees "We're closed" and "Opens tomorrow 10:00", no "Preparing". Also run the existing queue fidelity case. Expected: PASS ≤ 1%.
- [ ] **Step 6: Commit** `feat(queue): the TV follows opening hours`.

### Task 4: "New phone" flag on incoming QR orders (R10)

**Files:**
- Modify: `app/Http/Controllers/PosController.php` (`incoming` prop, ~line 69-71)
- Modify: `resources/js/components/pos/incoming-orders.tsx` (~line 43-50)
- Test: `tests/Feature/PosTest.php` or `tests/Feature/GuestOrderTest.php` (append)

**Interfaces:**
- Produces: incoming cards gain `new_phone: bool`. It is true when the bill already has orders on it (`! new_table`), this order has a `device_id`, and no other non-rejected, non-voided order on the bill has the same `device_id`.

- [ ] **Step 1: Write the failing test** `it('flags a QR order from a phone new to the bill')`: Agus orders from `agus-phone` and the cashier accepts it. Rina orders from `rina-phone` → her card `new_phone` true. Agus orders again from `agus-phone` → `new_phone` false. The first order on a free table → `new_phone` false (`new_table` covers it).
- [ ] **Step 2: Run** the file. Expected: FAIL.
- [ ] **Step 3: Implement** the server flag with one `exists` subquery per card, then the card badge `Badge tone="warning"`: `New phone on {bill guest}'s bill`. Its place is the line where `new_table` shows "first order" today.
- [ ] **Step 4: Run** the test, plus `tests/Browser/Fidelity/PosFidelityTest.php --filter incoming` (the fidelity seed has no flagged order, so the design is unchanged). Expected: PASS.
- [ ] **Step 5: Commit** `feat(pos): flag incoming QR orders from a phone new to the bill`.

### Task 5: Notes on ordered lines and receipts (R3d)

**Files:**
- Modify: `resources/js/components/pos/order-summary.tsx` ("Already ordered" rows, ~line 199-205)
- Modify: `app/Http/Controllers/ReceiptController.php` (line map: add `note`)
- Modify: `resources/js/components/maple/receipt-paper.tsx` (line rows) and `resources/js/lib/escpos.ts` (`receiptCommands`)
- Test: `tests/Feature/ReceiptTest.php` (append, or the existing receipt feature test), `tests/Browser/TakeawayItemsTest.php` or a new `tests/Browser/OrderNotesTest.php`

**Interfaces:**
- Produces: receipt line props gain `note: string|null`.

- [ ] **Step 1: Write the failing tests:**
  - Feature `it('puts each line\'s note on the receipt')`: pay an order with "Cheese Burger" (option "Extra cheese", note "no onion") and "French Fries" (no note). Receipt JSON `lines.0.note` = "no onion", `lines.1.note` null.
  - Browser `it('keeps a note on the ordered line until the order is done')`: send a dine-in order with note "no onion", reopen the bill in POS at 1440 and 800 → the "Already ordered" row shows "Note: no onion". Mark the order served → still shown. Open the receipt page after payment → "Note: no onion" under the item, after its options.
- [ ] **Step 2: Run** both. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - The ordered row adds `Note: {note}` in `text-caption text-muted-foreground` under the options. Bundle child lines show their own.
  - `ReceiptController` adds `'note' => $l->note`.
  - The paper and ESC/POS print `Note: {note}` under the options line, only when a note exists.
- [ ] **Step 4: Run** the tests, plus `tests/Browser/Fidelity` receipt and POS cases (fidelity seeds have no notes; if one does, keep the note visible: it is new content the user asked for, so put the design markup back for that row in the test, with a reason). Expected: PASS.
- [ ] **Step 5: Commit** `feat(pos): notes stay on ordered lines and print on the receipt`.

### Task 6: Negative stock shown as "Below zero" (R13)

**Files:**
- Modify: `resources/js/pages/ingredients/index.tsx` (stock cell ~line 205; tabs ~line 84-140)
- Test: `tests/Browser/IngredientStockTest.php` (create) or append to the ingredients browser test

**Interfaces:** none.

- [ ] **Step 1: Write the failing test** `it('shows stock below zero in red with its own marker')` at 375 and 1440: Frying oil at −1500 ml, Bun at 0, Cheese low.
  - The oil row shows "−1.5 L" with class `text-destructive` and the label "Below zero, record the purchase".
  - Bun shows "0 pcs" without that label.
  - The "Out of stock" tab count still counts both, and a "Below zero" chip/filter lists only the oil.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Stock cell: `text-destructive` plus a small caption when `stock_qty < 0`.
  - Add a filter chip "Below zero {n}" beside the existing tabs (not a new summary card), selecting `stock_qty < 0`.
- [ ] **Step 4: Run** the test and `tests/Browser/Fidelity` ingredient cases (the fidelity seed has no negative stock). Expected: PASS.
- [ ] **Step 5: Commit** `feat(ingredients): stock below zero is red with its own marker`.

### Finish

- [ ] Run the full suites serially (Feature + Unit, then Browser). Open a PR into `development` and merge when green (standing permission). Tell the user what changed on each screen.
