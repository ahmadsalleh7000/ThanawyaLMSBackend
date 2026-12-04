# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Laravel 13 (PHP ^8.3) backend for the Ahmed Programming Academy LMS. Two front doors:

- **JSON API** (`routes/api.php`, `app/Http/Controllers/Api`) consumed by a separate React SPA. Auth via Sanctum tokens.
- **Server-rendered admin portal** at `/admin` (`routes/web.php`, `app/Http/Controllers/Web/Admin`, Blade views in `resources/views/admin`). Session auth + CSRF. The React app has no admin code — admin features go here, not in the API.

UI strings are bilingual (Arabic primary, English); admin portal messages are Arabic. Translations live in `lang/ar` and `lang/ar.json`; `ApiLocale` middleware picks locale from `Accept-Language`.

## Commands

```bash
composer run serve        # dev server with raised upload limits (needed for lesson media); same as php -c php.ini artisan serve
composer run dev          # server + queue listener + pail logs + vite, concurrently
composer test             # config:clear then php artisan test
php artisan test --filter=SomeTest            # single class
php artisan test --filter='SomeTest::test_x'  # single method
vendor/bin/pint           # format (pint --test to check only)
composer run check:release   # ops:release-check + tests + pint --test
php artisan migrate:fresh --seed              # local dataset (MySQL db `ahmed_lms`)
php artisan db:seed --class=AdminTestingSeeder  # optional staff/finance/support QA fixtures
```

Tests run on in-memory SQLite (`phpunit.xml`), with sync queue and array mail — no MySQL needed. Seeders refuse to run in production.

Local accounts (password `password123`): `student@`, `parent@`, `admin@ahmed-lms.local`. AdminTestingSeeder staff: `{admin,finance,reviewer,content,support}.dashboard@test.local` / `TestingPassword123!`.

## Architecture

- **Thin controllers, logic in `app/Services`** (one service per domain: payments, reconciliation, exams, enrollment lifecycle, guardian invitations, etc.). Multi-step auth/registration flows live in `app/Actions/Auth`. Look for an existing service before adding logic to a controller.
- **Roles** (`role` middleware): `student`, `parent`, `admin`. Public registration only allows student/parent. Parents see only students linked via `ParentStudentLink`; guardian linking runs through `GuardianInvitation` + events/listeners/jobs (`GuardianInvitationCreated` → `QueueGuardianInvitationDelivery` → `SendGuardianInvitation`), with transport bound to the `GuardianInvitationTransport` contract.
- **Admin staff permissions**: every `/admin` route goes through `admin.permission` (`EnsureAdminPermission`), which maps the **route name** to a permission via wildcard patterns in `config/admin_roles.php` (`routes` key), then checks the staff role's permission list (`roles` key). A new admin route needs a name matching a pattern there, or it returns 403.
- **API auth has two modes** (`App\Services\ApiSessionService`): bearer tokens for every client by default (mobile app included), or — with `SANCTUM_SPA_COOKIES=true` and an origin in `SANCTUM_STATEFUL_DOMAINS` — a Laravel session cookie + CSRF for the SPA (`$middleware->statefulApi()`; login then returns `token: null`). Sign-in/out, "sign out other devices" and deactivation go through that service so both tokens and database sessions are revoked. The SPA side is `VITE_AUTH_MODE` in the frontend.
- **Middleware aliases** (`bootstrap/app.php`): `active` (deactivated accounts blocked), `password.changed` (forced password reset), `role`, `admin.permission`. Authenticated API routes use `auth:sanctum, active, password.changed`.
- **Exception handling** in `bootstrap/app.php`: API errors always JSON and sanitized (QueryException → generic message); every reported exception is also written to `application_incidents` via `IncidentService`.
- **Auditing**: admin mutations call `AuditService::record($request, $action, $model, $before)`.
- **Scheduled jobs** are defined in `routes/console.php` (announcements, assessment finalization, scheduled course actions, manual-payment expiry, reconciliation, backups, privacy retention...); command classes in `app/Console/Commands`.
- Design notes: `docs/academic-management-architecture.md`, `docs/instructor-scope-decision.md`.

## Security invariants (from README — keep them true)

- Prices come from the DB, never request input; enrollment for paid courses only after server-side payment verification (Stripe webhook verifies signed raw payload; manual payments go through admin review).
- Assessment answers are scored server-side; correct answers never sent in question payloads; published assessments are immutable until unpublished.
- Lesson media sits on the private disk; raw paths never returned; paid media requires enrollment and is served via 10-minute signed URLs; only preview lessons are public.
- Courses are archived, not deleted; lessons of published courses can't be deleted.
- Admins can't deactivate themselves or modify other admins via account operations; deactivation revokes all tokens.
