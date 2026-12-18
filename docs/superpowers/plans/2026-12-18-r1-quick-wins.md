# R1 · Quick wins Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Ship the six small post-demo revisions: #1 dashboard bottom row, #2 whole menu card adds, #4 Start shift modal on POS entry, #15 option groups lock at Max, #3c Open bills search, #13b "Pick ingredient".

**Architecture:** Front-end changes in existing components only: no new components, no schema, no server changes. Each task is one commit with its own test.

**Tech Stack:** Laravel 12 + Inertia React/TS, Tailwind v4, shadcn, Pest 4 (+ browser plugin).

**Spec:** docs/superpowers/specs/2026-12-18-revisi-mentor-design.md (section R1)

## Global Constraints
- Branch `rev/r1-quick-wins` from `development`. No AI attribution lines in commits. Do not push; the controller opens the PR.
- UI copy English, exactly as quoted below.
- Tests serial: `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`. `npx vite build` before any browser test run.
- Fidelity ≤ 1% via `Fidelity::assertMatches`; when a task changes a layout on purpose, update that screen's mask/baseline in the same commit and say why in the message. Never raise the limit.
- New interactive behaviour: keyboard works, accessible names set, `motion-reduce:` respected.
- Existing suites stay green; any existing test that breaks because of an intended change is updated in the same task, with the reason in the commit message.

## Review Focus
1. #4 modal blocking existing browser/fidelity tests that open `/pos` with no shift (POS fidelity, flow tests): they must open a shift first or close the dialog, not be weakened. Pinned in Task 3.
2. #2 double add: a click on the inner Add button must add exactly one line (bubbling). Pinned in Task 2.
3. #2 existing selectors `[aria-label="Add {name}"]` used by flow tests must keep matching exactly one element. Pinned in Task 2.
4. #15 group with `max_select` ≥ number of choices never locks anything; required-group validation (`missingGroup`) unchanged. Pinned in Task 4.
5. #3c search with a takeaway bill (no table) and a bill without guest name must not throw. Pinned in Task 5.

---

### Task 1: Dashboard bottom row (#1)
**Files:** `resources/js/pages/dashboard.tsx` (bottom row ~L294-298); `tests/Browser/Fidelity/DashboardFidelityTest.php` / `docs/design/1x/manifest.json` masks if needed; a feature/browser assertion where dashboard tests live.

- Remove the two bottom `StatCard`s (Total Orders, Total Revenue); `KitchenStrip` alone fills the row. Drop now-unused imports (`StatCard`, `CartIcon`, … only if unused).
- Test: dashboard as owner shows "Kitchen Status"; text "Total Orders" occurs exactly once (overview).
- Fidelity: dashboard keys (`dashboard-before-clock-in`, `dashboard-shift-active`, `shell-dashboard`) — re-run; if the bottom row now differs from the design, mask that row region in the manifest with reason "R1 #1: bottom cards removed by CEO decision".
- Commit `feat(dashboard): drop redundant bottom stat cards`.

### Task 2: Whole menu card adds (#2) (reviewed)
**Files:** `resources/js/components/pos/menu-grid.tsx` (card ~L52-82); test in `tests/Browser/` (new `MenuCardTapTest.php`).

- Card `div` gets `onClick={() => !i.sold_out && onAdd(i)}`, `cursor-pointer`, `active:scale-[0.98] motion-reduce:active:scale-100 transition-transform` (only when not sold out).
- The inner Add `Button` keeps `aria-label="Add {name}"` and stays the keyboard control, but **loses its own `onClick`**: its click bubbles to the card (one add). Ruling vs spec "card focusable": the card gets no role/tabindex — keyboard users use the existing Add button, which avoids a nested interactive (heart) inside a button. Note this in the commit message.
- Heart button: `onClick={(e) => { e.stopPropagation(); onFavourite(...) }}`.
- Sold-out card: no click handler effect, no pointer cursor.
- Tests (browser, `DemoSeeder`, `alwaysOpen()`, shift open):
  - clicking the card's photo of an option-less item adds one line (`Order Summary` shows qty 1);
  - clicking `[aria-label="Add {name}"]` adds exactly one line;
  - clicking the heart adds none and toggles favourite;
  - a sold-out card click adds none;
  - an item with options opens the pick sheet on card click.
- Commit `feat(pos): tap anywhere on a menu card to add it`.

### Task 3: Start shift modal on POS entry (#4) (reviewed)
**Files:** `resources/js/pages/pos/index.tsx`; reuse `ClockInDialog` (`components/maple/clock-in-dialog.tsx`); tests `tests/Browser/` (new `PosShiftPromptTest.php`); fix affected existing browser/fidelity tests.

- `const canShift = auth.user.permissions.includes('pos.shift')`; `const [prompt, setPrompt] = useState(!shift_open && canShift)`; `useEffect(() => { if (shift_open) setPrompt(false) }, [shift_open])`; render `{prompt && <ClockInDialog onClose={() => setPrompt(false)} />}`. No persisted dismissal.
- `NoShift` banner unchanged.
- Tests:
  - cashier, no shift → `/pos` shows the Start shift dialog; closing it shows "No shift is open. Start one to take orders.";
  - shift open → no dialog;
  - custom role with `pos.order` only (no `pos.shift`) → no dialog, banner "Ask a cashier to start one";
  - starting the shift from the dialog closes it and the cart can send.
- Run all `tests/Browser` files that visit `/pos` (grep `'/pos'`) and the POS fidelity test; fix any that now hit the dialog by opening a shift first (preferred) or closing the dialog — never by deleting assertions.
- Commit `feat(pos): prompt Start shift when entering POS without a shift`.

### Task 4: Option groups lock at Max (#15)
**Files:** `resources/js/components/item-sheet.tsx` (~L21-45); test new `tests/Browser/OptionLimitTest.php` (or extend `BundleFlowTest` style setup).

- In the group render: `const picked = value.filter((x) => ids.includes(x)).length; const full = g.max_select > 1 && picked >= g.max_select;` a choice is `disabled={c.disabled || (full && !value.includes(c.id))}`.
- Locked style = same `disabled:opacity-40`, **without** the " · unavailable" suffix (that stays only for `c.disabled`).
- Legend when `g.max_select > 1`: `{Required|Optional} · {picked} of {max} selected` replacing "up to {max}".
- `max_select === 1` behaviour unchanged; `missingGroup` unchanged.
- Tests (data: item with a group min 1, max 2, 3 choices — create via factories or use demo Cheese Burger if it matches):
  - after 2 picks the 3rd button is disabled and legend shows "2 of 2 selected";
  - unpicking one enables the 3rd;
  - group with max 3 and 3 choices never disables;
  - max 1 group: picking another replaces.
- Commit `feat(menu-options): lock remaining choices once Max is reached`.

### Task 5: Open bills search (#3c)
**Files:** `resources/js/components/pos/open-bills.tsx`; test in `tests/Browser/` (extend `DineInFlowTest` setup or new `OpenBillsSearchTest.php`).

- `SearchBar` (existing, as in `menu/index.tsx`) at the top of the sheet, placeholder "Search name or table…".
- Filter client-side, case-insensitive, on `guest_name`, `table`, `pickup_number` (null-safe). Empty query = all.
- No match (and bills exist): `EmptyState` title "No open bills match".
- Tests: two open bills (T4 "Rina", takeaway "Budi" without table) → typing "t4" leaves only T4; "budi" leaves the takeaway; "zzz" shows "No open bills match"; clearing shows both.
- Commit `feat(pos): search open bills by guest or table`.

### Task 6: "Pick ingredient" (#13b)
**Files:** `resources/js/pages/menu/index.tsx` (`SelectValue placeholder="Ingredient"` ~L597); `tests/Feature` or browser test that already opens the recipe editor (grep `Add ingredient`).

- Placeholder → `Pick ingredient`. Keep `aria-label="Ingredient"` on the trigger.
- Test: opening a new recipe row shows "Pick ingredient" (extend an existing menu browser test with one assertion).
- Commit `fix(menu): clearer ingredient picker placeholder`.
