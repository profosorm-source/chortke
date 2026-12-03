# Chortke — Helper Scripts

Development-support scripts for the chortke PHP platform.

> FIX-R36-W3 (F-A24a-10): این README قبلاً ۷ اسکریپت ناموجود
> (`unify_fonts.py`, `convert_inline_handlers.py`, `add_aria_labels.py`,
> `add_reduced_motion.py`, `reduce_admin_important_v2.py`,
> `remove_all_admin_important.py`, `redesign_help_videos.py`) و یک workflow
> ناموجود (`.github/workflows/ci.yml`) را مستند می‌کرد (مورد شناخته‌شدهٔ R32).
> محتوای واقعی دایرکتوری فقط ۳ فایل زیر است.

## View Lint (CI-critical)

**File:** `lint_views.py`

Runs a static check on all PHP view files (`views/**/*.php`) to catch:

1. **CRITICAL — Duplicate `class=` attribute on a single tag**
   Browsers silently drop the second `class=`, which breaks styling.
   This was a recurring bug; CI catches it before merge.

2. **CRITICAL — Inline event handler (`onclick=`, `onchange=`, etc.)**
   The project CSP nonce policy forbids inline script. Inline handlers
   trigger CSP violations. Use `data-action="fnName"` instead and
   register the function via `window.ChortkeActions` (see
   `assets/js/shared/event-delegation.js`).

3. **WARNING — Inline `style=` attribute**
   Inline styles are hard to maintain and don't work in dark mode. Move
   them to a CSS class.

Email templates (`views/emails/**`) are exempt from these checks because
email clients require inline styles and don't support external CSS/JS.

### Usage

```bash
# Quick check (exits 0 even on violations)
python3 scripts/lint_views.py

# Strict mode (exits 1 on any CRITICAL violation — used in CI)
python3 scripts/lint_views.py --strict

# Quiet mode (only summary)
python3 scripts/lint_views.py --quiet

# Lint specific file(s)
python3 scripts/lint_views.py views/admin/dashboard.php

# Lint specific directory
python3 scripts/lint_views.py views/user
```

### Composer integration

```bash
composer lint-views      # runs `python3 scripts/lint_views.py --strict`
composer ci             # runs security-check, lint-views, test, analyze
```

Note: `.github/workflows/ci.yml` در این ریپو وجود ندارد؛ اجرای lint از طریق
composer scripts (بالا) انجام می‌شود. اگر CI گیت‌هاب خواسته شد، workflow باید
ساخته شود — مستندکردنش بدون وجود فایل، doc-drift بود.

### Skipping the lint for a specific file

Add this comment anywhere in the file:
```php
<?php /* lint-views-ignore */ ?>
```

## UI Screenshots (dev-only)

**File:** `capture_ui_screenshots.js`

Playwright-based screenshot capture of the login/dashboard/tasks/lottery and
admin pages into `screenshots/`.

- **DEV-ONLY**: the hardcoded credentials (`user@chortke.ir` /
  `admin@chortke.ir` / `123456`) are the non-production seed users — the
  seed itself is refused when `APP_ENV=production` (FIX-S20-3). Never run
  this against real data.
- `CHROME_PATH` and `SCREENSHOTS_BASE_URL` env vars override the
  machine-local chrome path and base URL.

## Dev Router

**File:** `../dev-router.php` (repo root)

The legacy copy `scripts/dev-router.php` was deleted in FIX-R36-W4 (approved
dead-code batch, F-A24b-06/08). The single source of truth is the repo-root
`dev-router.php` — the one `rebuild-runtime.sh` actually launches — which
carries the FIX-S8-1 dot-segment/NUL guard.
