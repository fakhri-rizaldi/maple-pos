# Installable App (PWA), Locked to Landscape — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Staff can install Maple POS from Chrome ("Install app") on an Android tablet; the installed app opens full screen and stays landscape however the tablet is turned.

**Architecture:** A web app manifest served by Laravel (so it carries the outlet's app name), linked from `app.blade.php`, with `display: standalone` and `orientation: landscape`. PNG icons 192 and 512 from the Maple mark. No service worker (Chrome no longer requires one to install) and no offline mode.

**Tech Stack:** Laravel 12 route + Blade, static PNGs in `public/`, Pest 4.

**Spec:** conversation of 23 Dec 2026 — the user chose "tablet always landscape"; agreed: PWA lock now, APK (TWA) later only if needed; no "rotate your tablet" screen, because portrait tablet layouts (744/800) stay supported and iPad cannot be locked from the web (Rotation Lock on the iPad instead).

## Global Constraints

- Manifest: `name` = `Setting::get('app_name')`, `short_name` = `Setting::get('short_name')` (fallback to `app_name`), `start_url` `/dashboard`, `scope` `/`, `display` `standalone`, `orientation` `landscape`, `background_color` `#FCF8F4`, `theme_color` `#FCF8F4`, icons `/icons/maple-192.png` (192x192) and `/icons/maple-512.png` (512x512), `purpose` `any`.
- Served at `GET /manifest.webmanifest`, public (no auth, the login page links it), `Content-Type: application/manifest+json`.
- Guest QR pages keep working unchanged in a phone browser (the lock applies only to the installed app).
- No new dependency.

## Review Focus

- An outlet that renamed the app (Settings → app name): the installed name follows it (Task 1 test).
- The manifest must not need a session: fetched by Chrome without cookies (Task 1 test as guest).
- Portrait tablet in a normal browser still shows today's layouts (no CSS change in this plan).

---

### Task 1: Manifest, icons and the link

**Files:**
- Create: `app/Http/Controllers/ManifestController.php` (invokable)
- Create: `public/icons/maple-192.png`, `public/icons/maple-512.png` (from `public/favicon.svg`, cream background)
- Modify: `routes/web.php` (public route `manifest`), `resources/views/app.blade.php` (`<link rel="manifest" href="/manifest.webmanifest">` and `<meta name="theme-color" content="#FCF8F4">`)
- Test: `tests/Feature/ManifestTest.php`

- [ ] **Step 1: Write the failing tests:** `it('serves an installable manifest locked to landscape')` — as a guest `GET /manifest.webmanifest` → 200, header `application/manifest+json`, JSON has `display` `standalone`, `orientation` `landscape`, `start_url` `/dashboard`, icons with sizes `192x192` and `512x512` whose files exist in `public/`. `it('names the app after the outlet setting')` — `Setting::put('app_name', 'Kopi Senja')` → `name` `Kopi Senja`. `it('links the manifest from every page')` — `GET /login` contains `rel="manifest"`.
- [ ] **Step 2: Run** `php -d memory_limit=2G vendor/bin/pest tests/Feature/ManifestTest.php` — expected FAIL (404).
- [ ] **Step 3: Implement** controller, route, link, meta and the two PNGs (render the SVG with `qlmanage`/`rsvg-convert` if present, else draw with PHP GD from the SVG's shapes; check the result by eye).
- [ ] **Step 4: Run** the test, then `tests/Browser/Fidelity` login case and the full suites — expected PASS.
- [ ] **Step 5: Commit** `feat(pwa): installable app manifest, locked to landscape`.

### Finish

- [ ] PR into `development`, merge when green. Tell the user how to install on Android (Chrome ⋮ → Install app) and to use Rotation Lock on iPad.
