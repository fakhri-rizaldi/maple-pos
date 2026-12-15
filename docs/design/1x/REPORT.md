# Design fidelity report

Pixel diff of the live app against the FigCraft references in `docs/design/1x` (pixelmatch threshold 0.1, anti-aliasing ignored, masked pixels excluded from both counts). Ratios come from one full `php artisan test` run on branch `design-fidelity` (353 passed, 4 skipped; `npm run build` and `npx tsc --noEmit` clean). The harness appends each result to the git-ignored `tests/Browser/Fidelity/diffs/ratios.jsonl`.

Every key uses the 1% default threshold; none was raised. Component keys mask the FigCraft documentation header and the empty canvas beside the board (documentation, not a component), shown as "doc header" below.

| key | ratio | threshold | masks | intentional differences |
|---|---|---|---|---|
| login-desktop-default | 0.49% | 1% | 1: forgot PIN link (no such feature) | "Forgot PIN?" not rendered (masked); split layout starts at xl (design shows card at 1024); leaves use the kit svg |
| login-desktop-error | 0.68% | 1% | 1: forgot PIN link (no such feature) | PIN cells cleared after an error (design keeps dots); helper "Incorrect PIN. N attempts left." is user-approved |
| login-tablet-default | 0.76% | 1% | 1: forgot PIN link (no such feature) | see desktop; footer copy "outlet manager" |
| dashboard-before-clock-in | 0.83% | 1% | 6: header bell; clock/date; banner dots; sidebar nav list; Today's Overview: period picker (no period feature yet); user avatar photo (no avatar feature; initials shown) | Today's Overview has no period picker; sparkline is hourly sales; "Table T4" vs "Table 4"; no "See All" |
| dashboard-shift-active | 0.78% | 1% | 7: header bell; clock/date; shift elapsed time; banner dots; sidebar nav list; Today's Overview: period picker (no period feature yet); user avatar photo (no avatar feature; initials shown) | same as before-clock-in |
| pos-order-at-cashier | 0.66% | 1% | 19: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature | - |
| pos-takeaway-order-at-cashier | 0.66% | 1% | 19: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature | reference PNG is identical to pos-order-at-cashier; Hold / Pay now buttons |
| pos-incoming-orders | 0.61% | 1% | 20: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature; Accepted /... | only new orders listed (no Accepted/Rejected tabs) |
| pos-open-bills | 0.55% | 1% | 19: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature | - |
| pos-ready-panel | 0.40% | 1% | 20: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature; served car... | no served history/undo; toast has no "Mark served" |
| pos-ready-toast | 0.68% | 1% | 19: header bell; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avatar feature | - |
| pos-payment-cash | 0.58% | 1% | 21: header bell; QRIS/Debit option x2; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avat... | QRIS/Debit not rendered (empty slots); Split equally not rendered; times shown as clock times, not "2 min ago" |
| pos-payment-with-discount | 0.64% | 1% | 22: header bell; QRIS/Debit option x2; sidebar nav list; product card favourite heart: favourites do not exist x6; product card rating: ratings do not exist x6; header avatar photo: no avat... | user-approved: Cash preselected (design shows it unselected); revealed amount/change block masked |
| menu-all-items | 0.66% | 1% | 4: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); row "more" (...) menu: no per-row actions feature | "N sold out today" counts availability-off items; Prev button disabled on page 1 |
| menu-add-item | 0.53% | 1% | 6: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); row "more" (...) menu: no per-row actions feature; panel footer "Delete item": menu items cannot b... | "Options" tab kept (existing feature, not in design); Delete item not rendered |
| menu-edit-details | 0.71% | 1% | 6: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); row "more" (...) menu: no per-row actions feature; panel footer "Delete item": menu items cannot b... | "Options" tab kept (existing feature, not in design); Delete item not rendered |
| menu-edit-recipe | 0.57% | 1% | 6: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); row "more" (...) menu: no per-row actions feature; panel footer "Delete item": menu items cannot b... | "Options" tab kept (existing feature, not in design); Delete item not rendered |
| kitchen-columns | 0.57% | 1% | 9: clock; clock/date x7; kitchen/ sound-enable banner: browsers keep audio locked until the first tap, so the page asks for one (not in the design) | sound-enable banner added (autoplay rule); full-screen board with avatar dropdown |
| kitchen-new-order | 0.68% | 1% | 9: clock; clock/date x7; kitchen/ sound-enable banner: browsers keep audio locked until the first tap, so the page asks for one (not in the design) | - |
| queue-tv | 0.40% | 1% | 2: clock/date x2 | takeaway pickup numbers only (design also shows dine-in + guest names: privacy decision for Tony) |
| ingredients-all | 0.58% | 1% | 5: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); "Stock Opname" button: no Stock Opname feature; "up 12% in 30 days" cost note: no average-cost history feature | pagination shows 6 pages (design 2); Delete is Deactivate |
| ingredients-edit | 0.69% | 1% | 6: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); "Adjust in Stock Opname" link: no Stock Opname feature; "Last 30 days" cost change: no average-cost history feature; "Buy every" field: no purchase-interval feature | - |
| suppliers-all | 0.48% | 1% | 4: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); "Payment due" card: no supplier payment tracking feature | - |
| suppliers-detail | 0.73% | 1% | 4: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); "Send list on WhatsApp" button: no purchase-list feature | - |
| customers-all | 0.82% | 1% | 13: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); Export button (export not built); clock/dates | No "No phone" tab and no name-only rows (a guest without a phone is not a customer): the design's Melati gets a phone in the fixture; counts differ from the design's sample; no pager with one page |
| customers-detail | 0.94% | 1% | 19: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); Export button (export not built); clock/dates; visit dates | same as the list; Customers card caption reads "each one matched by phone" |
| customers-remove-data | 0.95% | 1% | 13: header bell; sidebar nav list; user avatar photo (no avatar feature; initials shown); Export button (export not built); clock/dates | same as the list; "Removed guest" instead of the design's "Guest C-0142" |
| users-all | 0.38% | 1% | 7: header bell; users default-shift column; sidebar nav list; user avatar photo (no avatar feature); users phone column (no phone field); users last sign-in column (no sign-in tracking); users 'On shift now' card (no attendance feature) | empty slots left for hidden columns; inactive "since" caption not rendered |
| users-edit | 0.71% | 1% | 12: header bell; users default-shift column; users default shift; users effective from; users days off; sidebar nav list; user avatar photo (no avatar feature); users phone column (no phone field); users last sign-in column (no sign-in tracking); users 'On shif... | header role reads Kasir (fixture has Kasir + direct permissions; design says Admin) |
| users-reset-pin | 0.36% | 1% | 8: header bell; users default-shift column; sidebar nav list; user avatar photo (no avatar feature); users phone column (no phone field); users last sign-in column (no sign-in tracking); users 'On shift now' card (no attendance feature); 'choose own PIN at nex... | - |
| access-roles | 0.27% | 1% | 5: header bell; sidebar nav list; user avatar photo (no avatar feature); role descriptions (roles have no description) | role card shows "N permissions" instead of description |
| access-add-role | 0.45% | 1% | 6: header bell; sidebar nav list; user avatar photo (no avatar feature); role descriptions (roles have no description) x2; add role description field (no role description) | - |
| tables-all | 0.88% | 1% | 14: header bell; QR code x12; sidebar nav list | - |
| tables-edit | 0.73% | 1% | 15: header bell; QR code x13; sidebar nav list | - |
| tables-print | 0.89% | 1% | 15: header bell; QR code x13; sidebar nav list | Print QR is a dialog on /tables; Download PNG/PDF, Manage areas, Wi-Fi not rendered |
| goods-receipts-all | 0.63% | 1% | 3: header bell; suggested to buy card; sidebar nav list | tab/card numbers differ in fixture; 360px spacer instead of Suggested to buy |
| goods-receipts-new | 0.64% | 1% | 2: header bell; sidebar nav list | - |
| stock-history | 0.81% | 1% | 3: header bell; Export button (Reports/export not built); sidebar nav list | no spoiled waste/opname rows; footer "of 22"; pages of 8 |
| settings-general | 0.68% | 1% | 8: header bell; settings section list; App name, Short name and WhatsApp fields (features not built; Restaurant name and Instagram are compared); Mark logo card (feature not built); Opening hours grou... | section "Tax & service"; Appearance section added (inside masked section list) |
| settings-printer-receipt | 0.90% | 1% | 8: header bell; settings section list; Test print button (feature not built); Printer status, connection, printing toggles and receipt content checks (features not built, four narrow masks; Paper width and Footer text are compared); sidebar nav list | receipt font Poppins, label "Invoice"; Save always enabled; no separate diff of receipt page (shared component) |
| shell-dashboard | 0.16% | 1% | 4: header avatar photo (initials in the app); header bell (no such feature); sidebar nav band; content column: the dashboard screen has its own task | tablet sidebar flyouts (user-approved); nav spacing verified by component-sidebar |
| component-button | 0.43% | 1% | 2: doc header + canvas | Loading spinner shown in app, absent in reference (column masked) |
| component-icon-button | 0.22% | 1% | 2: doc header + canvas | - |
| component-badge | 0.66% | 1% | 2: doc header + canvas | - |
| component-avatar | 0.19% | 1% | 3: doc header + canvas; Image row: the reference uses the sample portrait photo, which is a design asset and not part of the app | - |
| component-checkbox | 0.64% | 1% | 2: doc header + canvas | - |
| component-radio | 0.91% | 1% | 2: doc header + canvas | - |
| component-switch | 0.93% | 1% | 2: doc header + canvas | - |
| component-input | 0.40% | 1% | 3: doc header + canvas; Focus column: FigCraft draws a solid 3px primary stroke clipped at the component bounds (an artifact); the app keeps the 1px primary border plus the 30% ring every control uses | Focus ring: app uses 1px border + 30% ring |
| component-textarea | 0.79% | 1% | 2: doc header + canvas | - |
| component-select | 0.79% | 1% | 4: doc header + canvas; Open list: a Radix portal overlay in the app, laid out by the popper, not inside the cell; the trigger itself is compared | - |
| component-search-bar | 0.82% | 1% | 2: doc header + canvas | - |
| component-pin-input | 0.40% | 1% | 2: doc header + canvas | - |
| component-quantity-stepper | 0.51% | 1% | 2: doc header + canvas | - |
| component-image-upload | 0.98% | 1% | 3: doc header + canvas; Filled column: shows the sample burger photo, a design asset not in the app; Dragging column: only reachable by a real drag over the zone, cannot be forced from props | Dragging state cannot be forced |
| component-tabs | 0.35% | 1% | 2: doc header + canvas | - |
| component-pagination | 0.22% | 1% | 2: doc header + canvas | - |
| component-table-row | 0.96% | 1% | 6: doc header + canvas; Customer thumbnail: the reference uses the sample portrait photo, a design asset not in the app | - |
| component-stat-card | 0.32% | 1% | 8: doc header + canvas; Sparkline: the app has no sparkline on stat cards | no sparkline in app |
| component-card | 0.60% | 1% | 2: doc header + canvas | - |
| component-page-header | 0.71% | 1% | 1: doc header + canvas | - |
| component-empty-state | 0.50% | 1% | 2: doc header + canvas | - |
| component-toast | 0.90% | 1% | 2: doc header + canvas | - |
| component-dialog | 0.66% | 1% | 2: doc header + canvas | - |
| component-logo | 0.31% | 1% | 2: doc header + canvas | - |
| component-nav-item | 0.22% | 1% | 2: doc header + canvas | - |
| component-nav-group | 0.29% | 1% | 2: doc header + canvas | - |
| component-nav-sub-item | 0.38% | 1% | 2: doc header + canvas | - |
| component-sidebar | 0.31% | 1% | 3: doc header + canvas | - |

Component keys: 28 sets (the 27 atomic components plus the sidebar set); shell key: `shell-dashboard`.

## Skipped keys (4)

| key | reason |
|---|---|
| pos-split-by-item | guest split does not exist (no guest model; split is "tick lines to pay now") |
| pos-split-pay-share | guest split does not exist |
| pos-split-all-paid | guest split does not exist |
| pos-takeaway-paid | the pickup-number dialog after payment does not exist (the app redirects to the receipt page) |

## User-approved deviations

- Cash preselected in the payment dialog (design shows it unselected); the Cash tile and the amount/change block it reveals are masked on `pos-payment-with-discount`.
- Login shows "Incorrect PIN. N attempts left." (design shows it; needed a backend counter, also covers unknown usernames).
- Tablet (collapsed) sidebar: group icons open flyout sub-menus so Kasir can reach POS Menu and Stock; the design has no flyouts.
- Header role text reads "Kasir" on users/access keys (the design header says Admin but its own table calls the user Kasir); not masked. The menu and shell keys use an Admin fixture user, so their header role text is compared, not masked.
- Documented mask exception: the kitchen sound-enable banner is masked on the kitchen keys (browser autoplay rule; not in the design).
- Known minor: the lock on an unknown username expires after 24 h, so a locked-then-expired unknown name can be told apart from a known one.

Elements hidden or masked because the feature does not exist are mapped to phases in `docs/superpowers/phase1-followups.md`.
