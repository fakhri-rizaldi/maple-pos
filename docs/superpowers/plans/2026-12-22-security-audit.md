# Maple POS security audit Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development for the fix batches (Tasks 5–6). Tasks 1–4 run the `claude-security` plugin. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Find and fix the security holes that matter for a live café POS — public guest pages first, then money, then role permissions, then the rest of the repo — each fix pinned by a test.

**Architecture:** Three scoped `claude-security` scans (smallest blast radius first), one full-repo scan, one triage register the user approves, then fix batches on their own branches (one branch per batch), each finding reproduced by a failing Pest test before its fix. Static analysis only: nothing is attacked on staging or production.

**Tech:** Laravel 12 / PHP 8.4, Inertia React/TS, PostgreSQL, Reverb, Pest 4 (+ browser); `claude-security` plugin (scan → adversarial verification → tally; optional patch files).

**Spec:** user request 2026-12-22 ("audit security … buat plan nya"), run after the weekly quota resets (11:00). Surface map below was taken from `php artisan route:list` (133 routes, 9 without auth).

## Global Constraints
- **Read-only until Task 5.** Scans never change code, never send requests to `pos.fakhriproject.my.id` or any live server, never run migrate:fresh/refresh/reset, db:wipe or db:seed.
- **Secrets:** reports and chat never contain secret values (`.env`, Reverb keys, Gemini key, Resend/SMTP, R2, QZ signing key) — the plugin's redaction step stays on; findings quote the file:line, not the value.
- **Gate:** the triage register (Task 4) is approved by the user before any fix starts; Critical findings are reported to the user immediately, even mid-scan.
- Fix rules (Tasks 5–6): branch per batch from `development`; failing test first; no AI attribution in commits; merge after review + green suites (user's standing OK); tests serial `php -d memory_limit=2G vendor/bin/pest <paths>`, never `--parallel`; `npx vite build` before browser tests; Docker `docker compose up -d db`.
- Any UI touched by a fix is verified at **375 / 744 / 1024 / 1440** (no sideways scroll, touch ≥ 40 px below 1280, 1440 fidelity green, no new masks).
- Out of scope: Dokploy/server hardening, TLS, DNS, dependency CVE bumps other than flagging them (one line each in the register).

## Review Focus (what a real attacker at the café would try first)
1. **Guest QR (`/t/{token}`, `POST /t/{token}/orders`, `/t/{token}/orders/{order}`):** guessing or reusing a token; reading another table's or another phone's order by changing `{order}`; forging `price`/`unit_price`/`discount`/`menu_discount_id`/`device_id`/`bill_id` in the payload; ordering hidden/sold-out/archived items or another table's bill; flooding orders (rate limit).
2. **Money:** paying less than due, changing a promo line (locked since PR #53), negative/over-100 % discounts, double refund, refunding into a closed shift, split/idempotency-key replays across bills, voiding paid or cooking lines, waste-mistake on paid lines.
3. **Role permissions:** every route's `can:` middleware vs `PermissionSeeder` (Kasir, Dapur, Owner, custom roles); Owner-only data (costs, HPP, profit, phone numbers) leaking through Inertia props to other roles; IDOR on staff routes (`goods-receipts/{id}`, `payments/{id}/receipt`, opname, shared replacements).
4. **Other public surface:** `/login` (brute force, Turnstile, lockout/unlock), `/f/{token}` (feedback), `/queue` (TV — what it exposes), Reverb channel authorization (`routes/channels.php`), uploads (logo/menu photos: type, size, path), the demo reset flag `DEMO_RESET_ENABLED`.
5. **Data exposure:** guest names/phones (masked everywhere except where staff need them), Gemini calls never carrying names/phones, logs, CSV exports, error pages (no stack traces in production).

---

### Task 1: Scoped scan A — public surface (guest QR, feedback, queue, login, channels, uploads)
- [ ] Run `/claude-security`, choose **Scan the codebase → scoped**, scope: `routes/web.php` (public groups), `routes/channels.php`, `app/Http/Controllers/Guest/`, the feedback controller behind `f/{token}`, `QueueController`, auth/login controllers + Turnstile, `bootstrap/app.php`, upload handling (`SettingController`, menu photo upload), `app/Http/Middleware/`. Effort **medium**.
- [ ] Save the report path in `docs/security/2026-12-22-scan-a.md` (pointer + summary only, values redacted).
- [ ] Any **Critical** → stop and tell the user before Task 2.

### Task 2: Scoped scan B — money paths
- [ ] `/claude-security` scoped to `app/Services/PaymentService.php`, `OrderService.php`, `BillMath.php`, `MenuDiscounts.php`, `SharedCosts.php`, `StockLedger.php`, `app/Http/Requests/PayRequest.php`, refund/void/waste/split controllers, `CostBreakdown.php`. Effort **high** (money).
- [ ] Summary → `docs/security/2026-12-22-scan-b.md`.

### Task 3: Scoped scan C — role permissions
- [ ] `/claude-security` scoped to `routes/web.php` (all `can:` groups), `database/seeders/PermissionSeeder.php` + permission migrations, `app/Http/Middleware/HandleInertiaRequests.php`, every controller that passes Owner-only props (Dashboard, Insights, Menu, Costs, Customers, Sales report). Ask the scan to check each route against the role matrix and each Inertia prop against who receives it. Effort **medium**.
- [ ] Summary → `docs/security/2026-12-22-scan-c.md`.

### Task 4: Full-repo scan + triage register (user gate)
- [ ] `/claude-security` **whole repository**, effort **medium** (A–C already covered the hot spots; this catches the rest: exports, Gemini prompts, notifications, scheduled jobs, demo commands).
- [ ] If findings overlap with A–C, keep one entry. Run the plugin's **triage** on the combined list (three independent checks per finding).
- [ ] Write `docs/security/2026-12-22-findings.md`: one row per valid finding — id, severity (Critical/High/Medium/Low), area, file:line, how it is exploited in one sentence, proposed fix in one sentence, proposed batch. Dependency CVEs: one line each, no fix here.
- [ ] **Gate:** show the user the register (in Bahasa Indonesia, short), get approval or edits of severity/batches. No code changes before this.

### Task 5: Fix batch 1 — Critical + High (reviewed)
For each approved finding, in order of severity, on branch `fix/security-batch-1`:
- [ ] **Failing test first** reproducing the exploit, named `it('refuses <attack in plain words>')` in the matching Feature test file (e.g. `GuestOrderTest`, `PaymentTest`, `AccessTest`); for a leaked prop, assert the prop is absent for that role. Run it → FAIL for the right reason.
- [ ] Smallest fix at the trust boundary (validation, policy/middleware, query scoping, masking). Run the test → PASS.
- [ ] UI touched → browser check at 375/744/1024/1440 per Global Constraints.
- [ ] One commit per finding: `fix(security): <what is now refused>` — message names the finding id.
- [ ] Batch end: task review (opus) → fix round if needed → FULL `tests/Feature tests/Unit` + FULL `tests/Browser` → merge.

### Task 6: Fix batch 2 — Medium + Low (reviewed)
- [ ] Same loop as Task 5 on `fix/security-batch-2`. Lows that need a product decision (e.g. rate-limit values, how long a table token lives) are listed for the user instead of guessed.

### Task 7: Verification + close-out
- [ ] Re-scan only what changed: `/claude-security` → **Scan changes** on each merged batch (or `/security-review` on the branch before merge).
- [ ] Update `docs/security/2026-12-22-findings.md`: status per finding (fixed in PR #… / accepted risk with reason / deferred).
- [ ] Report to the user: what was found, what was fixed, what remains and why — short, Bahasa Indonesia.

## Cost & order notes
- Scans are the expensive part; scoped A → B → C first means the riskiest code is covered even if the quota runs out before Task 4.
- If the quota gets tight: finish the current scan, write its register entries, stop — the register is the hand-off for the next session.
