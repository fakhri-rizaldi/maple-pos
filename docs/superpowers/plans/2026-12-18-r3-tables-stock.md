# R3 · Tables, stock opname, TV filter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Whole table rows open their main action (#11), stock opname goes straight to a sheet that shows system qty and Difference with "empty = same as system" (#12), and the Order Status TV can show all orders with dine-in by table name (#10).

**Architecture:** `TableRow` gets one `onOpen` prop (click + Enter, ignores clicks on interactive children); pages pass their existing open handler. Opname keeps its service and statuses; `start` runs with scope `all` and no modal, the count page receives the live expected qty, and empty lines are filled with the expected qty at submit and flagged `left_empty` (one additive column). The TV reads a new setting `queue_display_scope`.

**Tech Stack:** Laravel 12 + Inertia React/TS, Tailwind v4, Pest 4 (+ browser).

**Spec:** docs/superpowers/specs/2026-12-18-revisi-mentor-design.md (section R3)

## Global Constraints
- Branch `rev/r3-tables-stock`, stacked on `rev/r2-inputs` (PR #37 not merged yet). No AI attribution lines in commits. Do not push.
- UI copy English, exactly as quoted below.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before browser tests.
- Fidelity ≤ 1%; an intended layout change gets a tight mask or hides only the new element, same commit, with the reason. Never raise the limit.
- Keyboard works (Tab + Enter on rows), accessible names, reduced motion respected.
- Migrations additive and safe on staging data. Never run migrate:fresh/refresh/reset, db:wipe, db:seed against the dev DB.
- Existing tests broken by an intended change are updated in the same task with the reason (e.g. the blind-count test) — never weakened otherwise.
- Since R1: `/pos` without a shift auto-opens Start shift; R2: numeric fields start empty with placeholders (`resources/js/lib/numeric.ts`), `SegmentedToggle` exists in `components/ui/segmented-toggle.tsx`.

## Review Focus
1. #11 a click on a switch, checkbox, link, button or the More menu inside a row must not also open the row. Pinned in Task 1.
2. #12 an ingredient already in another open opname (overlap rule) and a submitted-but-unapproved opname: "Start count" must not create a second one; it continues or shows the open one. Pinned in Task 2.
3. #12 a sale between start and submit: an empty line must take the expected qty at submit (not the start snapshot), so its difference is 0. Pinned in Task 2.
4. #12 reject/recount after submit: left-empty lines go back to empty (not to the auto-filled number). Pinned in Task 2.
5. #10 a dine-in order without a table (should not happen) must not break the board. Pinned in Task 3.

---

### Task 1: Whole row opens the main action (#11) (reviewed)
**Files:** `resources/js/components/ui/table.tsx` (`TableRow`); pages `suppliers/index.tsx`, `users/index.tsx`, `ingredients/index.tsx`, `menu/index.tsx`, `parameters/index.tsx` (`ValueTable`), and the already-clickable `customers/index.tsx`, `orders/index.tsx`, `goods-receipts/index.tsx`, `stock-opname/index.tsx`; tests `tests/Browser/RowOpenTest.php`.

**Interfaces — Produces:** `TableRow` prop `onOpen?: () => void`. When set: `cursor-pointer`, `tabIndex={0}`, `onClick` calls `onOpen` unless the event target is inside `button, a, input, select, textarea, label, [role=switch], [role=checkbox], [role=menuitem], [data-row-ignore]`; `onKeyDown` Enter (on the row itself) calls `onOpen`.

- Main actions: suppliers `setEditing(s)`; users `setEditing(u)`; ingredients `setEditing(i)` (archived rows: no row action — Restore stays a button); menu `setEditing(i)` (archived: none); parameters `onEdit(r)`; customers `setOpenId`; orders `setOpenId`; goods receipts and opname list `router.visit(...)` (replace their hand-written onClick with `onOpen`; drop now-redundant `stopPropagation` only where the ignore list covers it).
- Not in scope: access matrix, stock history, shifts (no main action), tables page (cards; leave).
- Tests (browser, owner):
  - Menu: click the name cell → edit sheet opens; click the availability switch → no sheet, availability toggles; open More menu → no sheet.
  - Suppliers: click the row → edit; click the WhatsApp link → no edit sheet.
  - Users: click the row → edit; click "Reset PIN" → reset dialog, not edit.
  - Keyboard: focus a menu row, press Enter → edit sheet.
- Fidelity: re-run Menu, Inventory, Customers, Orders, Parameters fidelity tests; cursor/focus changes shouldn't move pixels — fix only if they fail.
- Commit `feat(tables): open a row's main action from anywhere on the row`.

### Task 2: Stock opname straight to the sheet, with Difference (#12) (reviewed)
**Files:** `app/Http/Controllers/OpnameController.php`, `app/Services/OpnameService.php`, `app/Models/OpnameLine.php`, new migration `add_left_empty_to_opname_lines` (`boolean left_empty default false`); pages `stock-opname/index.tsx`, `count.tsx`, `review.tsx`; tests `tests/Feature/OpnameTest.php` (+ new cases), fidelity `OpnameFidelityTest` / manifest `opname-*`.

**Interfaces:** `OpnameService::start(...)` unchanged signature, called with scope `all`. New `OpnameService::open(): ?Opname` = latest opname with status in `Opname::OPEN`.

- **Start:** the index button is **Start count** when no open opname exists; it posts `scope: 'all'` (no dialog; title `Opname {date}` using the app's existing date formatter for Indonesian dates, e.g. "Opname 18 Des 2026") and lands on the sheet. When an open opname exists the button reads **Continue count** and visits it (status submitted → its normal show page). Server: `store` refuses a second one while `open()` exists (redirect to it with an info toast "A count is already open.").
- Remove the Start dialog and its scope UI from `index.tsx`. Keep `store` validation tolerant: `scope` defaults to `all`; old rows keep their stored scope text.
- **Count sheet** (`count.tsx`): columns Ingredient · Unit · **System** · **Counted** (input, placeholder = system qty formatted) · **Difference** · Note.
  - System = live expected (`OpnameService::expected()` per line, batched — no N+1; reuse the `pendingTotals` SQL approach).
  - Difference = counted − system, live while typing; `text-success` if > 0, `text-destructive` if < 0, muted if 0 or empty (empty shows "0").
  - Subtitle: "Count what's on the shelf. Leave a row empty if it matches the system." (replaces the blind wording on both editable and read-only).
  - Remove the "blind" comments/prop guards; update the blind-props test to assert the system qty is now sent (reason in the commit).
- **Submit:** empty lines allowed. For each line with `counted_qty === null` at submit: set `counted_qty = expected at submit bound` and `left_empty = true`. Drop the "N items are not counted yet." rule.
- **Reject/recount:** lines with `left_empty = true` go back to `counted_qty = null, left_empty = false`.
- **Review** (`review.tsx`): summary text "**{a} counted, {b} left empty (taken as system)**" above the table; left-empty rows show a muted "Left empty" badge. Approval and posting unchanged (left-empty lines have difference 0 → no movement, no reason needed).
- Update subtitles on index that mention blind counting.
- Tests (feature):
  - start without scope → opname with every active ingredient; second start → redirected to the same one, count unchanged;
  - start while one is submitted → no new opname;
  - count page props include each line's system qty;
  - submit with some empty lines → those lines get counted = expected and `left_empty = true`; approve posts movements only for real differences;
  - a sale of ingredient X after start, X left empty → difference 0 at approve;
  - reject → left-empty lines are empty again;
  - review props/summary counts `{a, b}` correct.
- Browser: start → sheet visible with System and Difference columns; typing a lower count shows a red negative difference.
- Fidelity: `opname-list`, `opname-count`, `opname-review` — the count screen intentionally adds columns: tight masks with reason "R3 #12: blind count removed (CEO request)".
- Commit `feat(opname): start straight to the sheet, show system qty and difference`.

### Task 3: Order Status TV filter (#10)
**Files:** `app/Models/Setting.php` (`DEFAULTS['queue_display_scope'] = 'takeaway'`), `app/Http/Controllers/SettingController.php` (update rules: `queue_display_scope` `in:takeaway,all`, same permission as the queue section), `app/Http/Controllers/QueueController.php`, `resources/js/pages/settings/index.tsx` (section `queue`); tests `tests/Feature/QueueTest.php` (or the existing queue test file), `SettingsFidelityTest` if the section changes.

- Settings → Queue display: a `SegmentedToggle` labelled "Show on the TV" with options **Takeaway only** / **All orders**, saved with the section's Save like other settings.
- `QueueController`: `takeaway` → today's query unchanged. `all` → also today's dine-in orders (same statuses), each shown as the bill's `diningTable->name`; skip rows without a table. Items stay strings; each table appears once per column; ready ordering by `ready_at` as today; `just_ready` may be a table name.
- Never include guest names, phones or items.
- Tests:
  - default → a cooking dine-in order at T4 is absent;
  - `all` → "T4" in `preparing`; marking it ready → "T4" in `ready` and not in `preparing`;
  - a takeaway pickup number still shows in both modes;
  - settings update rejects `queue_display_scope = 'foo'`.
- Commit `feat(queue): TV can show all orders, dine-in by table name`.
