# Operating costs and shared ingredients in HPP — design

Status: draft for the user's approval (approach B chosen by the user on 2026-12-20).

## Intent
Owners want menu margins that reflect what the outlet really spends, not only recipe ingredients. Two kinds of cost are missing today:
1. **Shared ingredients replaced by condition or schedule**, used only by some menus — e.g. 5 L of frying oil, changed when it turns dark (or every few days), used for fries and fried chicken.
2. **Monthly operating costs** paid whatever the sales — rent, staff wages, electricity, gas.

Today HPP = recipe × ingredient average cost (from Goods Receipts). Margins on Menu and Insights therefore look better than reality, and there is no net profit or break-even view.

## Goals
- **Layer 1 — shared ingredients by cycle.** The kitchen taps **"Change oil"** (generic: "Replace {ingredient}") when it replaces the batch. The batch leaves stock at average cost. A **cycle** is the time between two replacements. Cost per portion of a cycle = batch cost ÷ portions sold in that cycle of the menus linked to that shared ingredient. A menu's HPP adds the **average per-portion cost of the last 3 completed cycles** for every shared ingredient it is linked to (before the first completed cycle: show "not enough data" and add 0).
- **Layer 2 — monthly operating costs.** The Owner enters recurring monthly costs (name, category: Rent / Wages / Electricity / Gas / Other, amount, active from). **Overhead per portion** = total active monthly costs ÷ portions sold in the last 30 days (all menus). Shown next to HPP, never mixed into HPP.
- **Where it shows:**
  - Menu edit → a **cost breakdown**: Recipe ingredients · Shared ingredients (per linked item) · **HPP** (with % of price) · Overhead per portion · **Full cost** · **Net profit per portion**.
  - Insights → a **Monthly profit** panel: net sales, HPP total, operating costs, **net profit**, and **break-even portions per month** (operating costs ÷ average gross margin per portion).
  - A **Shared ingredient history** (per shared ingredient): each cycle's start/end, who replaced it, portions, cost per portion; cycles clearly shorter than the average are flagged ("changed early").
- **Permissions:** operating costs and profit views — Owner only (new permission `costs.manage`, Owner by default); "Replace" action — Dapur and Owner (new `stock.replace_shared` or reuse `stock.waste`; builder decides, keep the Roles matrix consistent).

## Non-goals
- No accounting ledger, no tax/VAT filing, no payroll (wage is a single monthly amount, no per-employee data stored).
- Service charge is not used to cover operating costs.
- No per-shift or per-day allocation of operating costs; monthly only.
- No automatic bank/expense imports.

## Anti-goals
- Overhead must never be written into recipes or stock movements (it is not stock).
- Shared-ingredient cost must never be charged to menus that don't use it (drinks don't carry frying oil).
- Existing gross margin numbers (Insights margin cards, menu margin) must not silently change meaning — the new numbers are labelled separately (HPP incl. shared ingredients vs. net after overhead).

## Approaches (considered)
- **A. Everything in recipes as estimates** — no new feature; wrong when volume changes; rent/wages don't scale with portions. Rejected.
- **B. Two layers (chosen):** shared ingredients by replacement cycle into HPP; monthly operating costs as overhead per portion, net profit and break-even.
- **C. Everything as monthly overhead spread over all menus** — simpler, but oil burdens drinks. Rejected.

## Decided with the user
- Approach B, both layers.
- Cycles are defined by the **replacement action**, not by days — works for "every 3 days" and "when it turns dark" alike.
- Example categories: rent, staff wages, frying oil (shared ingredient), electricity, gas.

- **Split of a shared ingredient across menus: equal per portion** (user picked A on 2026-12-20; weights may come later).

## Rules settled after the builder check
- **Computed on read, not snapshotted.** HPP add-on and overhead are planning numbers recomputed when a page opens; past orders and stored figures never change.
- **Portions in a cycle:** sum of qty of non-voided lines of linked menu items on orders the kitchen accepted (pending, cooking, ready, served, picked_up), whose order was created between the two Replace timestamps; refunded payments' lines and rejected/voided orders excluded. Bundles count their linked component units.
- **First Replace** only opens a cycle; the first completed cycle exists after the second Replace. With 1–2 completed cycles the menu shows the partial average labelled "from N cycles"; with none, "not enough data" and 0 is added.
- **Batch size is snapshotted** on each replacement (changing the setting later doesn't rewrite history).
- **Shared ingredients can't be added to recipes** (validation + hidden from the recipe picker).
- **Replace undo:** the same user can undo within 10 minutes; the Owner can delete a replacement any time; undo/delete writes a reversing stock movement and the cycle merges back.
- **Stock lower than the batch:** allowed, same as other stock moves (stock can go negative and triggers the existing low-stock alert).
- **Operating costs:** each has `active_from` and optional `active_until`; amounts are monthly and prorated per day for any period.
- **Overhead per portion (Menu view):** active monthly total ÷ portions sold in the last 30 days (rolling). Zero or no sales → shown as "—" (no division).
- **Monthly profit (Insights):** uses the page's selected period; operating costs prorated per day over that period; net sales = subtotal − discounts, before tax and service (same as the existing forecast/insights definition); HPP total = recipe cost + shared-ingredient cost of the period's sold portions; net profit = net sales − HPP total − operating costs; break-even portions = period operating costs ÷ average gross margin per portion (shown "—" when margin ≤ 0).
- **Permissions:** `costs.manage` (Owner) for operating costs, shared-ingredient settings and profit views; Replace action for Dapur and Owner (new `stock.replace_shared`, granted to Dapur by default); Kasir doesn't see it.

## Calls I made (correct me)
- Average of the **last 3 completed cycles** for HPP stability.
- Overhead denominator = **portions sold in the last 30 days**.
- Batch size per shared ingredient set once (e.g. 5 L); the Replace action deducts it via StockLedger as a new movement type `shared_replace` (shows in stock history).
- A shared ingredient is an existing Ingredient flagged "shared by cycle" with a list of linked menu items; it is not also put in those recipes.
- Gross margin in existing Insights cards keeps using recipe cost only; a later change may switch it.

## Left to the builder
- Table/column names, where the Replace button lives in the KDS header vs. the waste dialog, chart styling, exact Insights placement (follow existing panels), migration shape (additive).
