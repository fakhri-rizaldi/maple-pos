# R6 stage 4 - Master & settings pages audit (tablet + phone floor)
Login: hendra (Owner), DemoSeeder. Measured with a throwaway Pest browser script (deleted) at 744x1133, 800x1280, 1024x768, 375x812, plus 1280x800 for reference; each page and its "Add ..." sheet/dialog. Branch `development` @ 9161818.
Pages: Menu (Items / Bundles / Discounts), Ingredients, Suppliers, Users, Access (roles), Parameters, Tables, Operating costs (`/reports/costs`, `/reports/costs/shared`), Customers, Settings.
Sideways page scroll: 0 px in all 115 cells. No dialog taller than the viewport. Hidden native `<select>` / `sr-only` file inputs (1x1) ignored.

## Per page x viewport (OK / minor / broken)
| Page | 744x1133 | 800x1280 | 1024x768 | 375x812 |
|---|---|---|---|---|
| Menu items | minor | broken | broken | minor |
| Menu bundles | OK | minor | minor | OK |
| Menu discounts | OK | OK | OK | OK |
| Ingredients | minor | broken | broken | broken |
| Suppliers | minor | broken | broken | minor |
| Users | minor | broken | broken | broken |
| Access | OK | minor | minor | OK |
| Parameters | minor | broken | broken | minor |
| Tables | OK | minor | minor | OK |
| Operating costs (+ shared) | OK | minor | minor | OK |
| Customers | OK | minor | minor | OK |
| Settings | minor | broken | broken | broken |
| Add/Edit sheets + dialogs (all) | OK | OK | OK | OK |

## Findings
Global - 768-1279 px has no touch sizing: stage 1 `max-md:` sizes stop at 767 and these pages have no `pos-touch` root (only discount-list.tsx has it).
- Tabs 28 px (Items/Bundles/Discounts, categories, stock status, Active/Inactive, areas, customers), Add/Save buttons 38, filter Selects 38, row Edit IconButtons 24x24, users "Reset PIN" 26, tables "Print QR" 26 at 800 and 1024. 744 is fine (max-md).
- `Button asChild` links are not covered by `pos-touch` (selector is `button`/tab/radio/input): Ingredients "Stock Opname" 38, Tables "Manage areas" 26. Suppliers WhatsApp `<a>` is 16x24 at every width.
- Parameters group list buttons 36 at every width (744 too).
- SearchBar inner `<input>` is 18 px tall in a 40 px pill (only the text band focuses); `pos-touch` makes the input fill the pill.
- Sheets/dialogs already OK: every control >= 40 below 1280 (they are PosSheet/PosDialog with `pos-touch`); side sheets 480-600 px leave 144-320 px of page at 744-1024; Access "Add role" dialog keeps 16 px margins at 375.

Wide tables - fixed colgroups wider than the content box; scroll inside `Table`'s own wrapper, but its `scroll-cue` is `max-md:` only, so at 768-1279 there is NO cue:
| Table | min width | box 744 / 800 / 1024 | out of view at 800 (1024 shows one more column) |
|---|---|---|---|
| Menu items | 1056 | 670 / 617 / 841 | Availability, Updated, Edit, More actions (Delete / Restore only here) |
| Ingredients | 1055 | 670 / 617 / 841 | Cost, Lead time, Edit, Restore |
| Suppliers | 991 | 670 / 617 / 841 | Delivery, Items, This month, WhatsApp, Edit |
| Users | 1001 | 670 / 617 / 841 | Status, Last sign in, Reset PIN, Edit |
| Parameters (units) | 646 | fits / 617 / 535 | Edit |
| Access matrix | 466 | fits / fits / fits | (375 only, cue OK) |
- Every row except archived ones opens its edit sheet on tap (`TableRow onOpen`), so editing works without the hidden Edit icon; Delete (menu kebab) and Restore (archived menu/ingredient rows) are only in the hidden column. Also at 1280 (pre-existing, out of scope: >=1280 unchanged).

Settings - resources/js/pages/settings/index.tsx
- Section nav sits beside the form from md (`md:flex-row`, nav 260 px), leaving a ~340 px form at 800: logo "Replace" off-screen (clipped, no scroll) at 800.
- Open days row (`flex gap-1`, seven w-9 buttons) is clipped: Sa, Su off-screen at 800 and 1024; Fr, Sa, Su at 375 - Saturday/Sunday cannot be toggled.
- Below md the nav is a horizontal scroller (944 px in 712 / 343) with no cue: Notifications, Appearance (744) and five sections (375) are hidden with no hint.
- Inputs/Save 38 at 800/1024.

Phone floor (375)
- Ingredients: header row doesn't wrap -> "Add ingredient" off-screen (primary action unreachable); filter row (`ml-auto flex`, search w-60 + Select) pushes "Filter by category" off-screen.
- Users: same filter row -> "Filter by role" off-screen. Menu already has the `max-sm:` pattern (search `max-sm:flex-1`, row `max-sm:w-full`).
- All other pages: primary actions in view; wide tables scroll inside their box with the cue; Tables area tabs scroll with cue.

Exempt / note only
- Costs-shared "Operating costs" is an inline text link in a sentence (19 px) - inline-link exception.
- Discount sheet Rp/% radios 32 px at 1280 only (>=1280 unchanged).

## Prioritized
1. Settings Open days clipped (Sa/Su, Fr at 375) and "Replace" off-screen at 800 - data can't be set on a tablet.
2. Ingredients/Users primary action + filter off-screen on a phone (375).
3. Wide master tables at 768-1279 hide row actions with no cue (menu Delete/Restore only reachable by an unsignalled sideways scroll).
4. All controls 24-38 px at 768-1279 on every master page; asChild link buttons and Suppliers WhatsApp link outside `pos-touch`.
5. Parameters group list 36 px at all widths; Settings nav hides sections with no cue below md.
