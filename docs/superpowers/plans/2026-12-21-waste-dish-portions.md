# Waste a dish, Portions sold, favicon, clock-in close Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Four small user requests (2026-12-21): log a wasted dish in one go; show portions sold on the Sales Report; Maple leaf favicon; no duplicate close on the Clock-in dialog.

**Spec (approved by the user 2026-12-21, in chat):**
- Log waste gets a **"Waste a dish"** mode: a menu combobox (type to search) + portions; the dish's recipe ingredients prefill × portions (editable: change qty, remove, add rows); reason required (same list); saving records one waste movement per ingredient with the note "{n} × {menu name}" (+ reason/note). The per-ingredient mode stays. Option choices and shared-by-cycle ingredients are not prefilled.
- Sales Report gets a **"Portions sold"** KPI card: paid portions in the selected period (bundle components count per item; refunded payments and voided lines excluded), with helper text that says it counts paid portions (the overhead divisor counts kitchen-accepted portions over the last 30 days).
- **Favicon** = the Maple leaf logo of the app (an uploaded Mark logo in Settings still wins, as today), incl. apple-touch-icon.
- **Clock-in dialog** (Opening cash): remove the top-right X, keep Cancel (Esc and outside click still close).

## Global Constraints
- Branch `feat/waste-dish-portions` from `development`. No AI attribution lines in commits. Do not push.
- **Responsive (user rule):** every UI change verified at 375, 744/800, 1024 and 1440 — no sideways scroll, nothing off-screen, touch ≥40 px below 1280; 1440 fidelity green with no new masks (decorative new elements may use the shared `data-fidelity-hide`, or be hidden by script in the specific fidelity test with a reason).
- Stock only via `StockLedger`; money logic unchanged. Reuse `components/ui/combobox.tsx` (merged in PR #51).
- Tests serial `php -d memory_limit=2G vendor/bin/pest <paths>`; never `--parallel`; `npx vite build` before browser tests; never migrate:fresh/refresh/reset, db:wipe, db:seed.

## Review Focus
1. Waste a dish: one submit = all lines or none (transaction), idempotent (double tap logs once), stock check per line with the same rule/message as single waste, permission `stock.waste`.
2. Prefill math: recipe base_qty × portions ÷ yield as recipes are costed; units shown in the ingredient's base unit.
3. Portions sold equals Σ Qty sold of the Items ranking for the same period (plus bundle components), and is 0-safe.
4. Favicon fallback when no Mark is uploaded; cache-busting so browsers pick the new icon.
5. Clock-in dialog still closable by keyboard (Esc) and by Cancel; no orphan focus.

---

### Task 1: Waste a dish (reviewed)
**Files:** `app/Http/Controllers/WasteController.php` (new `storeDish`, route `POST stock-waste/dish` name `stock.waste.dish`, `can:stock.waste`; `dialogProps()` adds `dishes`: active non-archived menu items with recipe lines `[{ingredient_id, base_qty}]` excluding shared ingredients, and `yield` if recipes use one), `resources/js/components/pos/waste-dialog.tsx` (mode toggle "Ingredient" / "Dish"), tests `tests/Feature/WasteTest.php` (+ dish cases), `tests/Browser/` (Kitchen + Stock History waste dialog at 375/800/1440).
- Request: `{idempotency_key: uuid, menu_item_id, portions: int 1–99, lines: [{ingredient_id, qty (base unit) > 0}] 1–50, reason (waste_reason rule), note?}`. One transaction; lock ingredients in id order; per line the same stock check/message as `store`; each movement `waste_spoiled` with note "{portions} × {menu name} · {reason}{ · note}" and idempotency key `{key}:{ingredient_id}` (or a parent key — keep idempotent and reject reuse for another dish with 409).
- UI: combobox "Menu item", portions stepper, editable rows (ingredient combobox + qty + base unit symbol + remove), "+ Add ingredient", reason select, note, Save. Toast "Waste logged".
- Tests: dish with 2-line recipe × 2 portions → two movements with the right qty and note; edited/removed row respected; over stock → 422 on that line, nothing saved; double submit same key → once; Dapur allowed, Kasir 403; browser at 375/800/1440: pick dish, rows prefill, save.
- Commit `feat(stock): log a wasted dish in one go`.

### Task 2: Portions sold card (reviewed)
**Files:** the Sales report controller/service that builds `kpis` (find `kpis.orders`), `resources/js/pages/reports/sales.tsx` (KPI grid), `tests/Feature/SalesReportTest.php`, `tests/Browser/Fidelity/SalesReportFidelityTest.php` (hide the new card by script with reason "Portions sold card" if the 1440 reference changes), CSV summary row "Portions sold".
- `kpis.portions = {value, change_pct}` = Σ qty of paid, non-voided order lines (bundle components counted, not the bundle header if bundles store a header line) on payments in the period window, refunds excluded — same population as the Items ranking. Card label "Portions sold", helper "Paid portions · overhead uses kitchen-accepted portions (30 days)". KPI grid stays tidy at 375/744/1024/1440 (wrap, no overflow).
- Tests: portions equals the Items ranking total; refund excluded; previous-period change %; CSV row.
- Commit `feat(reports): portions sold on the sales report`.

### Task 3: Favicon + clock-in close (reviewed)
**Files:** `public/favicon.svg`, `public/favicon.ico`, `public/apple-touch-icon.png` (generate from the Maple leaf SVG in `resources/js/components/maple/logo.tsx`; ico 32/16, png 180×180 with background colour of the brand), `resources/views/app.blade.php` (add `?v=2` cache-buster to the default icons), `resources/js/components/maple/clock-in-dialog.tsx` (hide the dialog's built-in close X — `showCloseButton={false}` or equivalent; keep Cancel), tests (`tests/Browser/` clock-in dialog has no X button, Esc closes; feature/HTTP test that `/favicon.svg` contains the leaf path or the head links have `?v=2`).
- Commit `chore(ui): Maple favicon; single close on the clock-in dialog`.
