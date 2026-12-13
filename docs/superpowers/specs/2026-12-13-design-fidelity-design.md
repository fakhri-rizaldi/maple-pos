# Maple POS · Design fidelity design: "the app looks exactly like FigCraft"

Date: 2026-12-13 · Owner/developer: the user · Status: draft for approval (builder check done)

## 1. Intent

Phase 1 works, but its screens do not match the FigCraft design ("Maple Design System", pages 02–33). The
plan only described each screen's content, the design PNGs were treated as loose references, and no check
compared the app with the design. The user wants the app to look **exactly like the FigCraft design**:
same layout and the same atomic components. Separately, the app turns dark on devices in dark mode because the
starter kit follows the OS setting; the user wants a light/dark toggle in Settings instead.

## 2. Goals

1. **Layout and atomic components 100% as in FigCraft** for every Phase 1 screen that has a design: same
   structure, sizes, spacing, radii, colours, typography (Poppins weights), shadows, icons and component variants.
2. **Proof, not opinion:** every designed screen has an automated visual comparison against its FigCraft render at
   the same viewport, with data regions masked; it fails above a threshold and runs in the test suite.
3. **Theme:** default light; a Light / Dark choice in Settings; the app never follows the OS on its own.
4. Keep everything Phase 1 already does (228 tests stay green).

## 3. Rules agreed with the user (2026-12-13)

- **Data may differ.** Names, numbers and photos come from the seeders, not from the design samples.
- **Show only elements of features that exist.** Elements whose data already exists are built now
  (e.g. Dashboard *Recent orders*, *vs yesterday* on stat cards). Elements of features not built yet are **not
  shown at all** (e.g. notification bell, banner carousel dots, header search, menus of later modules).
- Approach **A**: bottom-up (atomic components → app shell → screens) with automated visual diff + side-by-side
  review. (B = eyeballing only and C = code generation from FigCraft were rejected: B cannot prove "100%",
  C produces brittle code that bypasses the atomic components.)

## 4. Non-goals

New features; guest QR pages (they have no FigCraft design — they keep using the atomic components);
pixel parity for dark mode (FigCraft screens exist in light only; dark is checked for contrast/readability);
screens of later phases (Order History, Shift Logs, Reports, Attendance, Insights, Customers, Stock Opname,
Parameters, Notifications, Bundles).

## 5. Sources of truth

| What | Where |
|---|---|
| Screen renders | FigCraft live (port 7979), exported at **1×** to `docs/design/1x/` (the existing 0.5× PNGs stay for reading) |
| Exact values (sizes, gaps, radii, tokens, variants) | `~/Project/maple-design-system-work/figcraft/build_figcraft.py` (renderers `r_*` and screen functions) |
| Tokens | `~/Project/maple-design-system/packages/brand/src/theme.css` + FigCraft variables (Semantic Light/Dark) |
| Component variants | `docs/design/components/*.png` + FigCraft component sets (exported at 1×) |
| Icons | The design's own icon set (`ICONS` in build_figcraft.py), ported as React SVG components (lucide-react is replaced wherever the design uses its own icon) |

## 6. Approach (A) in detail

1. **Reference export** — export every designed Phase 1 screen and every component set from FigCraft at 1× to
   `docs/design/1x/` with a manifest (screen → viewport, frame size, design route, mask regions).
2. **Atomic components** — bring `components/ui/*` and `components/maple/*` to exact parity with the component
   sets (every variant/state), using build_figcraft.py values. `/dev/kit` renders each component set in the same
   arrangement as its FigCraft block, so it can be diffed too.
3. **App shell** — sidebar (Expanded/Collapsed/Sheet, item styles, logo lockup), header (title, user block;
   no search, no bell), page header, page background, content widths.
4. **Screens** — one task per screen group (Login; Dashboard; POS + payment + ready/incoming/open bills/takeaway;
   Menu List + panels; Kitchen Display; TV queue; Ingredients; Suppliers; Users; User Access; Tables + print;
   Goods Receipt; Stock History; Settings + receipt). Missing-but-cheap elements are built (with feature tests
   for any new data such as recent orders and vs-yesterday).
5. **Visual diff** — a Pest browser helper screenshots a route at the design viewport (1440×960 desktop frames;
   1280×800 kitchen; 1920×1080 TV; 1024×768 tablet login) with fixed demo data, masks the declared data regions,
   and compares with the 1× reference using `pixelmatch` (dev dependency). Threshold: ≤ 1% differing pixels
   outside masks per screen (my call; tuned on the first screen, then fixed). Diff images are saved for review.
6. **Theme** — remove the "follow OS" logic (blade inline script, `system` mode); add `Appearance: Light / Dark`
   to Settings, stored per device (cookie read by the server so the first paint is right). Settings becomes
   reachable by every signed-in user **for this section only**; the other sections keep their permissions.

## 7. Decisions from the builder check (my calls, user may override)

1. **Deterministic fidelity data.** A test-only `FidelitySeeder` reproduces the design's sample content and
   row/card counts (names, prices, photos, number of rows) so page heights and wrapping match; masks are only
   for values that cannot be fixed (clock time, dates, QR codes). The app's demo seeder stays as it is
   ("data may differ" applies to the app, not to this test fixture).
2. **Reference export is a hard gate (task 0).** Done from FigCraft live via the figcraft-fast CLI (not the
   MCP), at 1×, with a manifest. No upscaling of the 0.5× PNGs.
3. **Threshold.** pixelmatch `threshold: 0.1`, anti-aliasing detection on; the ratio is differing pixels ÷
   **unmasked** pixels; gate **≤ 1%**. A calibration task on the Login screen fixes these numbers first. If a
   screen cannot get under 1% after its structure matches, its threshold may be raised to at most 2% with the
   reason written in the manifest (font rasterisation only; never to hide a layout difference).
4. **Where the diffs run.** A Pest group `fidelity` inside the normal suite (`php artisan test`), so they gate
   the PR like the other browser tests. References (1× PNGs) are committed under `docs/design/1x/`; diff
   outputs go to a git-ignored folder.
5. **Elements hidden by the rule.** The sidebar nav list in the design includes later-phase modules, and the
   header has a bell/search: on screen diffs those regions are **masked**; the nav items themselves are verified
   at component level (Nav Item / Nav Group / Nav Sub Item variants) and the shell task compares spacing of the
   items that do exist. References are not edited in FigCraft.
6. **Settings › Appearance for everyone.** The Settings sidebar item shows for every signed-in role; the
   Appearance section is open to all, every other section keeps its current permission (RBAC tests updated:
   Dapur sees only Appearance and still gets 403 when saving outlet/printer fields).
7. **Theme storage.** A plain (non-HTTP-only) `appearance` cookie, values `light`/`dark`, default `light`,
   read by the server for the first paint. Guest QR pages and the TV queue are always light; the login page
   uses the cookie if the device already has one.

## 8. Constraints

English UI/code; ponytail code style; TDD for any new data (recent orders, vs-yesterday); no AI attribution in
commits; work on a feature branch from `development` (`design-fidelity`), merged by PR after review;
accessibility never cut (contrast in both themes, focus states).

## 9. Risks

- **Font rendering** differs slightly between FigCraft and Chromium → thresholds + masks; text that wraps
  differently is fixed by matching widths, not by raising thresholds.
- **Design vs reality**: a few designed screens show states the app reaches differently; the task picks the
  closest real state and documents any intentional difference in the manifest.
- **Icon swap** touches many files; done once in the atomic step.

## 10. Left to the builder

Exact mask rectangles, how the diff helper is structured, file names of icon components, and the order of
screens within a task.
