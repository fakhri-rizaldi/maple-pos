# Post-demo revisions (mentor demo 17 Dec 2026) — design

Status: every item decided by the user on 2026-12-18, item by item, except R5 (waits for the System Analyst) and R6 (waits for the stage order). Source notes, in Indonesian, with the user's wording: `docs/revisi/2026-12-17-presentasi-mentor.md`. Item numbers (#1–#17) match those notes.

## Intent
The CEO, the mentor and QA/PM tried the POS after the 17 Dec demo. Their feedback has one theme: **Indonesian cashiers want speed and few surprises**. That means:
- big tap targets;
- no dead clicks;
- reminders before mistakes, not errors after them;
- one clear way to pay;
- messages that a non-technical user understands.

## Non-goals
- No dynamic QRIS or payment gateway. Debit stays "coming soon".
- No equal split.
- No new roles or permissions, except where an item says so.
- No translation of the UI to Indonesian. UI text stays English.
- Insights items deferred before the demo (Indonesian Gemini text, the "Accuracy" label, partial-day chart, single-card gap) are **not** in this spec.

## Global constraints
- UI copy is English, plain, short. Repo docs are English, except `docs/revisi/*`, `docs/dokploy.md`, `docs/demo-script.md` and `docs/printer.md`.
- Every new interactive element:
  - works with the keyboard (Tab, Enter/Space, arrows where it is a choice);
  - has an accessible name;
  - respects `prefers-reduced-motion`.
- Reuse what exists: `components/ui/*`, `components/maple/*`, `Notify` / `NotifyEvents`, `ClockInDialog`, `PosSheet`/`PosDialog`, `lib/money.ts`. Add a new component only where this spec names one.
- Tests:
  - Pest 4, serial only: `php -d memory_limit=2G vendor/bin/pest <paths>`, never `--parallel`.
  - Run `npx vite build` before browser tests.
  - Each item gets at least one feature or browser test that pins its behaviour.
- Fidelity tests (`Fidelity::assertMatches`, `docs/design/1x/manifest.json`, limit 1%):
  - When an item changes a layout on purpose, update the mask or baseline for that screen in the same commit, and say why in the commit message.
  - Never raise the limit.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` or `db:seed` against the dev DB.
- Migrations must be additive and safe on staging data.
- Never use FigCraft or the Figma MCP.
- Commits and PRs carry **no AI attribution lines**.
- Git flow:
  - One branch and one PR per batch, against `development`.
  - Merging needs the user's explicit OK.

## Batches (order of work)

| Batch | Branch | Items | Size | Status |
|---|---|---|---|---|
| R1 Quick wins | `rev/r1-quick-wins` | #1, #2, #4, #15, #3c, #13b | S | Ready |
| R2 Inputs & messages | `rev/r2-inputs` | SegmentedToggle, #14 (incl. #13a), #13c, #16 | M | Ready |
| R3 Tables, stock, TV | `rev/r3-tables-stock` | #11, #12, #10 | M | Ready |
| R4 Bills & payment | `rev/r4-bills-payment` | #3a, #3b, #6, #9, #5, #8 | L | Ready |
| R5 Takeaway items | `rev/r5-takeaway-items` | #7 | M | **Blocked: packaging fee (SA)** |
| R6 Mobile | `rev/r6-mobile-*` | #17 | L | **Blocked: stage order + cashier device** |

Why this order:
- R1 is independent and small.
- R2 builds the toggle and the input rules that R3 (#10, #12) and R4 (#9, #16 in payment) use.
- R4 rewrites the POS payment flow, so it comes after the small POS fixes.
- R5 builds on R4's Order Summary bill mode.
- R6 comes last, because every earlier batch changes the screens it would make responsive.

---

## R1 · Quick wins

### #1 Dashboard: drop the redundant bottom cards
- In `resources/js/pages/dashboard.tsx`, remove the **Total Orders** and **Total Revenue** `StatCard`s from the bottom row. Today's Overview already shows both.
- **Kitchen Status** (Pending / Cooking / Ready) stays whole and fills the row.
- Remove imports that become unused.
- Test: the dashboard renders Kitchen Status. "Total Orders" appears once on the page, in the overview. Update the fidelity baseline/mask for the dashboard.

### #2 POS: the whole menu card adds the item
- In `resources/js/components/pos/menu-grid.tsx`, the card itself is the add control. Tapping anywhere on it calls `onAdd(item)`; items with options still open the pick sheet.
- The favourite heart keeps its own action and does not add (stop propagation).
- A sold-out card is not clickable and stays dimmed.
- Keyboard: the card is focusable and Enter/Space adds.
- The **Add +** button stays visible as a visual cue. Clicking it must not add twice.
- Press feedback: a slight scale-down on `:active`, none under reduced motion.
- Accessible name: "Add {name}".
- Tests (browser):
  - clicking the card's photo adds one line;
  - clicking the heart adds none;
  - a sold-out card adds none.

### #4 POS: Start shift modal on entry
- On `pages/pos/index.tsx` mount, if `!shift_open` and the user has `pos.shift`, open `ClockInDialog` automatically.
- Closing it without starting leaves the existing `NoShift` banner.
- The modal opens again on the next visit to POS. Use no stored dismissal.
- Users without `pos.shift` get no modal; the banner says "Ask a cashier to start one".
- The rule follows the permission, not the role name.
- When a live reload flips `shift_open` to true, the dialog closes.
- Tests (browser):
  - a cashier with no shift sees the dialog on `/pos`;
  - with a shift open there is no dialog;
  - a custom role with `pos.order` but without `pos.shift` sees no dialog.

### #15 Option groups lock at Max
- In `resources/js/components/item-sheet.tsx`, when the picked count in a group equals `max_select` (and `max_select > 1`), the unpicked choices become `disabled` and visibly dimmed. Unpicking one enables them again.
- `max_select === 1` keeps today's replace behaviour.
- The legend shows "**{n} of {max} selected**" when `max_select > 1`.
- A choice locked by Max looks different from one that is "· unavailable" (sold out): sold out keeps its label, while a locked choice is just dimmed.
- The same component serves the guest QR menu, which gets the same behaviour.
- Test: with Cheese Burger-like data (min 1, max 2, 3 choices), after 2 picks the third is disabled; after unpicking one, it is enabled.

### #3c Open bills drawer: search
- In `resources/js/components/pos/open-bills.tsx`, add the existing `SearchBar` at the top.
- It filters client-side, case-insensitive, on guest name, table name and takeaway pickup number.
- Empty search shows all bills. No match shows the empty state "No open bills match".
- Test: typing a table name leaves only that bill.

### #13b "Pick ingredient"
- The ingredient select placeholder in the recipe/choice line editor (`pages/menu/index.tsx`, `SelectValue placeholder="Ingredient"`) becomes **"Pick ingredient"**. This applies to both the Recipe and the Options tabs.

---

## R2 · Inputs & messages

### SegmentedToggle (new component)
- File: `resources/js/components/ui/segmented-toggle.tsx`.
- Two or more labelled options with **one sliding highlight** (`translate-x`, about 200 ms, the same easing and colours as `switch.tsx`). Under reduced motion the highlight moves without animation.
- Semantics: `role="radiogroup"` with `role="radio"` items; arrow keys move the choice.
- Props: `value`, `onValueChange`, `options: {value, label}[]`, `size: 'sm' | 'md'`, `aria-label`.
- Users: #16, the inside of an input. Optionally #10 in Settings.
- Add it to `pages/dev/kit.tsx`.
- Test: an arrow key changes the value. The active item has `aria-checked=true`.

### #14 Numeric fields: empty + placeholder (includes #13a)
Rule for every numeric or rupiah input in the app (about 15 forms: menu, bundle, ingredients, goods receipts, waste, tables, parameters, suppliers, Settings Insights/notification limits, clock-in, payment, split):
- A **new** form shows the field **empty**, with a grey placeholder of the default (`0`, `1`, `Rp 0`). Typing replaces nothing.
- A **saved value of 0** shows empty with placeholder `0`. Other saved values show as they are.
- On submit, an empty **optional** field is sent as its default. Do this in the form layer, or in the server's `prepareForValidation`, whichever the form already uses; keep one way per form.
- **Required (empty is an error, not 0):**
  - Amount received (cash) keeps the pay button disabled;
  - Opening cash at Start shift → "Enter the cash in the drawer, or 0";
  - Menu price;
  - Goods Receipt line qty and price.
- **Stock opname counted qty** follows #12: empty means the system quantity, and the placeholder shows the system quantity.
- Menu Options defaults (#13a): Min placeholder `0`, Max placeholder `1`, price change placeholder `Rp 0`; empty is saved as those.
- Prefer a fix in the shared input (`components/ui/input.tsx` / `maple/formatted-input.tsx`) over per-form patches.
- Tests: menu options saved with empty Min/Max/price store 0/1/0. Start shift with an empty opening cash shows the error. One browser test types `5000` into an empty price and sees `5.000`, not `05.000`.

### #13c Plain validation messages for nested fields
- Raw paths like `The option_groups.0.choices.2.name field is required.` must never reach the user.
- For every request with array rules (menu item options and recipe, bundles, goods receipts, stock opname, payments/split), add `attributes()` / `messages()` so messages read as plain English with **1-based** positions:
  - `option_groups.*.choices.*.name` required → "Choice {c} in option {o} needs a name."
  - `option_groups.*.name` required → "Option {o} needs a name, like \"Temperature\"."
  - max < min → "Option {o}: Max can't be smaller than Min."
  - `recipe.*.ingredient_id` required → "Recipe row {r}: pick an ingredient."
  - Write the others in the same style.
- Build the messages in one small helper, reused by the requests. Do not hand-write every index.
- Test: posting a menu item with an unnamed third choice returns exactly "Choice 3 in option 1 needs a name." Add a grep-style test that no request in `app/Http/Requests` or the controllers with array rules is left without attributes. Keep that test simple.

### #16 Discount: Rp / % toggle inside the field
- In `components/pos/payment-dialog.tsx` (and `split-dialog.tsx` if it has discount cells), the discount `Cell` gets a `SegmentedToggle` **inside** the field on the right: `Rp | %`. Rp is the default.
- Rp mode: thousands dots as you type.
- % mode: 1–100. Above 100 the field is invalid, with the message "Max 100%".
- Switching mode clears the field.
- The rupiah result beside it stays as it is (`−Rp 3.500`).
- The old "type `%` yourself" parsing is no longer reachable from the UI.
- `parseDiscount` can stay for the server shape: send `{type, value}` as today. **No server change.**
- Widen the cell or dialog so it still fits at 1280 px; the 1280/1366 table overlap tests stay green.
- Tests:
  - a 10% line discount on Rp 50.000 shows −Rp 5.000;
  - 150% is invalid;
  - switching mode clears the value.

---

## R3 · Tables, stock, TV

### #11 Whole table row opens the main action
- Add row-click support to the shared table (`components/ui/table.tsx`): an `onRowClick` / `href` on `TableRow`, with a pointer cursor, and the row focusable with Enter.
- Clicks that start on an interactive child (button, a, input, select, `[role=switch]`, `[role=checkbox]`, or anything inside an action cell) do nothing on the row.
- Apply it to every listing page with a main action. Decide each page's main action (Edit or View) from what the action column offers today, and list the mapping in the PR description.
- No row click on input tables: `stock-opname/count.tsx`, `goods-receipts/edit.tsx`.
- Destructive actions are never the row action.
- Tests: on Menu, a click on the name cell opens the edit sheet; a click on the row's delete button does not open it. On Orders, a row click opens the detail.

### #12 Stock opname: straight to the sheet, with Difference
- **Start count** creates the opname without a modal.
  - Scope: all active ingredients.
  - Title: "Opname {d M Y}" in Indonesian date format, as the app formats dates.
  - Then it opens the sheet.
  - If an unsubmitted opname exists, the button reads **Continue count** and opens it. At most one draft at a time.
- Remove the "What to count" modal and its scope options from the UI. Keep server compatibility for existing rows; old rows keep their stored scope text.
- **Blind count is removed.** The count sheet gets columns:
  - Ingredient, Unit;
  - **System**: system quantity at start, plus movements since, as the review computes it today;
  - **Counted**: input, placeholder = system qty;
  - **Difference**: live; green if more, red if less, grey if 0;
  - Note.
- An **empty counted qty means "same as system"**. Submit is allowed with empties. Store them so review and posting treat them as counted = system, with difference 0. Mark them as "left empty" (a nullable flag or null counted, whichever the model allows without breaking posting).
- **Review (Owner)** shows a summary "**{a} counted, {b} left empty (taken as system)**", and marks the empty rows.
- Approval stays required. Posting to stock history is unchanged for real differences.
- Update the page subtitles that mention blind counting.
- Tests:
  - start → sheet with every active ingredient, without a modal;
  - a second start continues the same draft;
  - submit with empties → review shows the left-empty count, and approval posts no movement for them;
  - a counted row with a difference still posts.

### #10 Order Status TV: All orders / Takeaway only
- New setting `queue_display_scope`: `takeaway` (default, today's behaviour) or `all`.
- Edit it in **Settings → Queue display**, with the permission that already guards that section, using a SegmentedToggle or the existing radio pattern.
- `QueueController`:
  - `takeaway` keeps today's query.
  - `all` also includes today's dine-in orders in the same statuses, shown by **table name**, because dine-in has no pickup number.
  - Never show guest names, phones or items. This rule already holds.
- The board keeps two columns. Items are strings (pickup number or table name); the same table appears once per column.
- Tests:
  - default → no dine-in;
  - `all` → a cooking dine-in order shows its table name under Preparing;
  - a ready one shows under Ready.

---

## R4 · Bills & payment

### #3a Open bills count
- The POS **Open bills** button shows the count of `open_bills`, e.g. `Open bills 3`, using the existing badge style. It updates live through the existing `LIVE` reload.

### #3b Notifications: new open bill, items added to a bill
- Two new `NotifyEvents::EVENTS` in group *Orders*:
  - `bill_opened`: label "New open bill", hint "First order of a table or an unpaid takeaway".
  - `bill_items_added`: label "Items added to an open bill", hint "Another order joins an open bill".
  - Both: `how` `Popup`; `roles` `['Owner', 'Kasir']`; `skip_actor` true; `bell` true; `needs_action` false; `open` `pos.order`; tone `info`.
  - For the Owner the bell is enough. Keep `how` `Popup` per the design pattern; the Owner gets it in the bell through the matrix.
- Fire them from `OrderService` when an order becomes part of a bill:
  - a cashier dine-in order is created;
  - a QR order is **accepted**: not when it is waiting, so it never doubles with `qr_order_waiting`;
  - a takeaway is **held** (opened unpaid).
- The first order of the bill fires `bill_opened`; later ones fire `bill_items_added`.
- Titles: "Open bill · {table|Takeaway} · {guest}", detail "{n} items". Added: "Items added · {table} · {guest}", detail "+{n} items (order {k})".
- Wrap the calls in `Notify::safely`. Use idempotency keys per order.
- The Settings matrix shows them automatically.
- Tests:
  - a dine-in first order notifies another cashier and the Owner, not the actor;
  - a second order fires the added event;
  - a QR order fires only on accept.

### #6 Split bill: by item only
- Remove **Equally** from `split-dialog.tsx`, along with `PaymentService::payShare`, `PaymentController::share`, `ShareRequest`, the `payments.share` route and their tests.
- Before removing, check the code path for open bills already split equally:
  - if any could exist, keep a read-only way to finish them, as the existing per-share payment;
  - otherwise reject a new equal split with a clear message.
- Pick the simpler path, and write the check in the PR.
- By item stays: a guest pays their items and may leave; the bill stays open for the rest.
- Lines added after a split started show as unassigned, and the cashier assigns them.
- Test, the end-to-end scenario: guest A pays their items, then guest B's table orders more, then B pays, then the bill closes.

### #9 Static QRIS
- **Settings → Payment** (new section, permission `settings.outlet`): upload a QRIS image (jpg/png, size limit as for the logo), shown with a preview. It is stored like the logo (`Storage` public disk, setting key `qris_image_path`).
- Enable the `payment_methods` row for QRIS (non-cash, `is_cash=false`) when an image is set. Without an image QRIS stays "coming soon".
- Payment UI (Pay bill, takeaway Pay now, split per item):
  1. The cashier picks QRIS.
  2. The image shows large, with "Pay exactly Rp {total}".
  3. **Payment received** records the payment: change 0, received = total.
  4. **Cancel** goes back to the method choice.
- There is **no reference number**. Debit stays "coming soon".
- Cash shift totals already count cash only (`ShiftService::cashTotals`).
- Show the QRIS total on the shift close summary and in the Sales report by method, if they don't already list methods.
- Tests:
  - no image → QRIS disabled;
  - with an image → a takeaway paid by QRIS records the QRIS method and change 0;
  - shift expected cash excludes it.

### #5 Confirm paying before Served; the table stays occupied
- **Pay bill** on a dine-in bill where any accepted line is not served/picked up opens a confirm dialog:
  - text: "{n} items not served yet ({x} Cooking, {y} Pending). Take payment now?";
  - buttons: **Cancel** / **Take payment**.
- No dialog when everything is served, and none for takeaway.
- **Table occupancy:** a paid dine-in bill whose orders are not all served/picked up keeps its table occupied. The table frees when the last order is served.
  - Implement it where occupancy is computed (`TableController` / `has_open_bill`, and the guard that refuses a second bill at an occupied table), not by keeping the bill `open`.
  - Payment closing stays as `closeIfDone`.
- The kitchen flow and the `order_ready` notification are unchanged after payment.
- Tests:
  - paying with a cooking order shows the confirm;
  - after paying, the table is still occupied and a new bill there is refused;
  - after marking it served, the table is free.

### #8 Open bills open and pay in the Order Summary
- Tapping anywhere on a bill card in the Open bills drawer closes the drawer and loads that bill into the **Order Summary**. This is "bill mode":
  - Header: "{table|Takeaway} · {guest} · Open bill" with ✕. The ✕ leaves bill mode and returns to an empty cart.
  - **Already ordered**: read-only lines with qty, price and a status chip (Pending/Cooking/Ready/Served). They cannot be removed or changed here; voids stay in their existing flow.
  - **New items**: menu taps in bill mode add to a "new items" list for this bill.
  - Totals for the whole bill.
- Buttons in bill mode (dine-in):

| State | Button |
|---|---|
| new items present | **Send to kitchen** only. It adds an order to this bill, as today. |
| no new items | **Pay bill**. It opens payment, or split by item, with #5's confirm first. |

- Remove the combined **Pay** (send + pay) for dine-in, both in a new order and in bill mode. A new dine-in order has **Send to kitchen** only.
- Remove the **Pay** action from the Open bills drawer. The drawer becomes a tappable list, which is the only path to pay a dine-in bill.
- **Takeaway is unchanged:** **Pay now** (pay first) and **Hold**. A held takeaway appears in Open bills as "Unpaid". Tapping it loads it in bill mode, with **Pay now**.
- Keep live updates: if the bill closes or changes while loaded, refresh it. If it is no longer open, leave bill mode with a short toast.
- Tests (browser):
  - tap a bill → its lines show with statuses;
  - add an item → only Send to kitchen shows → after sending, Pay bill shows → paying runs the #5 confirm when needed;
  - the drawer has no Pay button;
  - a takeaway new order still shows Hold + Pay now.

---

## R5 · Takeaway items in a dine-in bill (#7) — blocked
Do not start until the user gives the System Analyst's answer on the **packaging fee** (whether there is one, and how much).
- A per-line flag `is_takeaway` (additive migration on `order_lines`).
- In the Order Summary, new items and bill-mode lines not yet served get a **Takeaway** checkbox under the line. A **Takeaway all** button toggles every line that is not served.
- Served lines cannot change.
- Changing a pending or cooking line updates the Kitchen Display live.
- Label it **TAKEAWAY** on the KDS and the kitchen ticket, and "(Takeaway)" on the receipt. Never use "Bungkus".
- The lines stay on the dine-in bill and are paid with it.
- **No service charge** on takeaway lines. Tax as normal.
- The packaging fee rule comes from the SA answer.

## R6 · Mobile responsive (#17) — blocked
Do not start until the user confirms the stage order and whether cashiers use a tablet or a phone. Proposed stages, each its own branch and PR:
1. Owner on a phone (375 px): Dashboard, Insights, reports, bell, approvals.
2. Cashier on a tablet (768 px): POS, Open bills, payment.
3. Kitchen on a tablet: KDS, goods receipt, waste, stock opname.
4. Master and settings pages.

Each stage adds browser tests at its width for the pages it covers. A wide table on a phone keeps its key columns plus the row click (#11), or becomes cards.

## Left to the builder
- Exact component boundaries inside a file, test names, and CSS details within the design tokens.
- Where a choice is open, the builder picks the smaller change and writes it in the PR description.
