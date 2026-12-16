# Phase 3b · Attendance, notifications, staff, full Settings — design

Status: approved by the user 2026-12-16. Clock-in approach, forgotten clock-out, extra days and access decided by the user.

## Intent
Finish the "people & ops" half of Phase 3 from the FigCraft design. The owner should be able to see who worked when, and change a day's shift. Each role should hear about the things it must act on. Staff accounts should carry the details the design shows.

## Goals

### 1. Attendance (Reports › Attendance, FigCraft p.19: overview, current week, staff detail, change shift)
- **Clock in / Clock out for every active staff member**, separate from the cash shift. It is a row in the sidebar footer, above the signed-in user, visible to every signed-in role (see Shell placement).
  - For a cashier, opening the cash shift also clocks them in if they aren't clocked in yet: one tap.
  - Closing the cash shift does **not** clock them out.
  - At most one open attendance record per user. Clock-out is the user's own action, or the Owner's fix-up.
- **Schedule per user**: a default shift (start–end), days off (weekdays), and **effective from**. Both are edited in Users (goal 3).
  - Changes apply from the effective date. Past days keep the schedule they were recorded with, so schedule history is kept.
  - Shift choices come from a new Parameters group **Shift templates** (e.g. 08:00–16:00, 16:00–23:00).
- **Day status** per user per business day, as in the legend: On time, Late (> 5 min after scheduled start; the threshold is a setting), Absent (scheduled, no clock-in by the end of the day), Leave, Off, Upcoming. Overtime is shown in the staff detail ("Overtime 40 min").
- **Overview**:
  - Month picker and week tabs (Week 1 · 1–7 …).
  - Cards: On shift now, Late this week, Absent this week, Hours this week. Each card compares with the previous period.
  - Table: staff, role, schedule, a status chip per day, Present, Late, Hours (week), Month to date. Staff filter.
  - Export (CSV, `reports.export`) reuses the 3a CSV helper.
- **Staff detail** sheet: week navigation; In, Out and Hours per day with status notes; Edit schedule (opens Users edit); Export.
- **Change shift** dialog (permission `staff.shifts`, already seeded) for one day only:
  - Options: Usual shift / Different hours / Day off / Leave (not counted as absent) / Swap with another staff member (both shifts change for that day).
  - Optional reason.
  - The default schedule stays as it is. The day shows a swap mark. The change is written to the audit log.
- Permission to view Attendance: the existing `staff.attendance` key (Owner).

### 2. Notifications (FigCraft p.32: owner bell, cashier popups, Settings › Notifications)
- **Bell on every staff screen**, in the sidebar footer next to the user; below 768px in the phone header (see Shell placement).
  - Unread count.
  - Tabs: All / Unread / Needs action.
  - Grouped Today / Earlier.
  - Each item has a deep-link action (Open shift, Goods Receipt, Reset PIN, Review …).
  - Mark all read; per-item read on open.
  - Items are kept 30 days.
- **Settings › Notifications matrix**: event × role (Owner, Kasir, Dapur, and any custom role) checkboxes.
  - The fixed **How** per event comes from the design: Sound + popup / Popup / Sound / Bell.
  - Limits: Order late after (reuses the Kitchen late setting), Cash difference, Price increase %, Voids per shift.
  - Users holding the permission that acts on an event (e.g. `stock.opname_approve`) get it even without the role tick.
- **Events in this phase** (rows from the design):
  - Orders: new table QR order waiting, order ready to serve / pick up, item voided after cooking started, refund done, many voids by one cashier.
  - Kitchen: new order to cook, order late, menu sold out.
  - Stock: ingredient below minimum, opname waiting for approval, purchase price went up, delivery expected today.
  - Staff & cash: cash difference at close shift, staff late or absent, account locked, supplier payment due (3 days before).
  - Reports: daily sales summary at closing time.
  - **Weekly insights ready** moves to Phase 4, together with Insights.
- The existing realtime popups (QR order, ready, sold out) keep working, but are driven by the matrix: Sound and popup play only on devices where a ticked role is signed in.
- Time-based events (delivery today, payment due, absent, daily summary) run from the scheduler. **Staging must run the `scheduler` role** (`docker/entrypoint.sh scheduler`) as its own Dokploy service.

### 3. Users and staff extras (FigCraft p.23, p.22)
- Users list:
  - Columns: phone, default shift, status (Active / Locked with "5 wrong PINs" + Unlock / Inactive "since …"), last sign-in.
  - Cards: Active staff, On shift now (from Attendance), Locked, Inactive.
  - Filters: All / Active / Inactive, role filter, search.
- Edit user:
  - Upload photo, with initials when there is none. The sidebar user avatar shows the photo on every screen.
  - Phone (optional).
  - Default shift, effective from, days off.
  - 6-digit PIN block: "Set · last changed …" and Reset PIN.
  - Active toggle.
  - **Choose own PIN at next sign-in**: a Reset PIN option. After that user signs in, they must set a new PIN before anything else.
- User Access: **role descriptions** on the list cards and in the Add role field.
- Login "Forgot PIN?" stays informational: ask the Owner. No self-service recovery.

### 4. Full Settings (FigCraft p.31)
- General: App name / Short name, Mark logo, WhatsApp (opening hours already shipped).
- Notifications section (goal 2).
- Tables: "Add Wi-Fi name and password", printed on the QR tent. "Manage areas" links to Parameters › Table areas.
- **Dashboard banner** and **Insights** sections stay hidden until Phase 4 (roadmap).

## Non-goals
- Payroll and wages.
- GPS or photo clock-in.
- Weekly rota planning beyond default shift + one-day changes.
- Self-service PIN recovery.
- Insights, the banner and QZ Tray (Phase 4).
- Queue TV showing guest names: this is a privacy decision pending with Tony.

## Constraints
- FigCraft fidelity ≤ 1%. Export the p.19, p.22, p.23, p.31 and p.32 frames headless as new keys, and unmask only what is built.
- RBAC tests for every new route.
- No N+1 queries.
- Migrations safe on staging data. Existing users get no schedule, so their days show "—"; they are never counted absent.
- Business day is Asia/Jakarta.
- Phone numbers and photos are never sent to external services.

## Approaches
| | Clock-in model | Picked |
|---|---|---|
| A | Separate attendance clock in/out for all staff; cashier's shift open also clocks in | **Yes** (user) |
| B | Derive attendance from sign-in/sign-out | No: shared tablets and staff who never sign out make it wrong |

| | Notification store | Picked |
|---|---|---|
| A | Laravel database notifications + Reverb broadcast for popups/sound | **Yes**: built in, per-user read state, works with the existing Echo setup |
| B | A custom events table | No: re-implements read state for no gain |

## Calls I made (correct me)
- Late threshold default 5 min, as a setting.
- Absent is decided at the business-day end, by a scheduled job.
- Shift templates live in Parameters.
- Closing the cash shift does not clock out.
- Forgot PIN stays informational.
- Weekly insights notification moves to Phase 4.

## Owner decisions (2026-12-15)
- **Forgotten clock-out:** at the business-day end the open record is auto-closed at the scheduled end time and flagged "No clock-out". If there is no schedule, it closes at the clock-in time, so 0 hours. The Owner can edit In/Out times; every edit is audited.
- **Clock in on a day off or with no schedule:** always allowed. It is recorded as an **Extra** day: hours counted, no Late status. It is never counted as Absent.
- **Access:** the Attendance page (`staff.attendance`) and Change shift / Leave (`staff.shifts`) are Owner-only by default; other roles can be ticked in User Access. Other staff see only their own Clock in/out control and status.

## Shell placement (revised 2026-12-16)
The user removed the desktop header (PR #17), so what the design puts there moves:
- **User + photo:** sidebar footer (already built as `NavUser`).
- **Bell:** sidebar footer, next to the user; stacked above the avatar when the sidebar is icon-only; in the phone header below 768px. The panel itself follows the design and opens beside the sidebar.
- **Clock in / Clock out:** one row above the user: "Clock in", or "On shift since 08:02" with Clock out (asks for confirmation). Icon-only sidebar: one icon button with a tooltip. The dashboard's existing Clock In / Close Shift button stays the cash shift.
- Clocking out while the user's cash shift is open is allowed, with a warning in the confirmation.

## Details settled after the builder check (my calls)
- **Business-day end:** the 04:00 Jakarta cutoff that `BusinessDay` already uses. A late shift that crosses midnight belongs to the day it started.
- **"Needs action" tab:** events with a deep-link action that hasn't been done yet (e.g. opname not yet approved, PIN still locked). They disappear once the action is done.
- **Event → permission mapping:**
  - opname waiting → `stock.opname_approve`
  - account locked → `master.users`
  - purchase price up, delivery today, below minimum, supplier payment due → `stock.receive`
  - cash difference, many voids, refund → `reports.orders`
- **Who receives events:**
  - A new custom role starts with no ticks.
  - Owner receives Bell events regardless of ticks.
  - The "How" per event is fixed by the design.
- **Different hours:** a day set to "Different hours" uses those hours for Late, Hours and Overtime. Overtime = worked minus scheduled, shown when it is over 15 min.
- **Swap:** allowed only with someone scheduled to work that day (not off, on leave, or without a schedule).
- **Leave:** single-day per change; several days means several changes.
- **"On shift now x of y":** y = staff scheduled today.
- **Wi-Fi:** name and password are plain settings, visible to users with outlet settings, and printed on the tent.
- **Photos:** stored on the same disk as menu photos (public now, R2 after the Render move). Never sent to AI or other external services.

## Left to the builder
- Table shapes (attendance, schedules history, day changes).
- Notification class layout.
- Photo storage path (public disk, as for menu photos).
- Exact CSV columns.
