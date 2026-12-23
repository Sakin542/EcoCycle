# EcoCycle API (Laravel backend)

REST API for the EcoCycle Smart Waste Management & Recycling Platform.
Laravel 12 · PHP 8.2+ · MySQL 8 · Laravel Sanctum · Docker · Mailpit.

- API reference: [API.md](API.md)
- OpenAPI 3.1 spec: [docs/openapi.yaml](backend/docs/openapi.yaml)
- Profile & addresses: [profile-address-management.md](profile-address-management.md)
- Waste categories & items: [waste-category-management.md](waste-category-management.md)
- Waste reporting: [waste-reporting.md](waste-reporting.md)
- Report verification & cleanup: [waste-report-verification.md](waste-report-verification.md)
- Waste collection: [waste-collection-management.md](waste-collection-management.md)
- AI photo analysis: [waste-vision.md](waste-vision.md) (models trained in `ml/`, see [ML.md](ML.md))
- Database: [architecture](database-architecture.md) · [relationships and ER diagram](database-relationships.md) · [setup, migrations and seeders](database-setup.md)

| Service | URL | Notes |
| --- | --- | --- |
| API | `http://127.0.0.1:8080/api/v1` | health check: `/api/v1/health` |
| phpMyAdmin | `http://127.0.0.1:8081` | log in with `root` / `root123` |
| Mailpit | `http://127.0.0.1:8025` | catches email when `MAIL_HOST` points at Mailpit |
| Reverb (WebSockets) | `ws://127.0.0.1:8085` | live notifications; see [realtime-notifications.md](realtime-notifications.md) |
| MySQL | `127.0.0.1:3307` | container port 3306 is not published |
| React app | `http://localhost:5173` | `frontend/`, `npm run dev` |

`root` / `root123` are **development-only** credentials. Never use them in production.

## Quick start (Docker)

From the project root:

```bash
cp backend/.env.example backend/.env
docker compose run --rm --no-deps --entrypoint "" backend composer install
docker compose run --rm --no-deps --entrypoint "" backend php artisan key:generate
docker compose up -d
docker compose ps
```

On start, the backend container runs `migrate --force` and the (idempotent) seeders, then
serves on port 8080. `docker compose ps` should show `ecocycle-mysql` and `ecocycle-backend`
as **healthy**.

| Command | What it does |
| --- | --- |
| `docker compose up -d` | Start MySQL, phpMyAdmin, Mailpit and the API |
| `docker compose ps` | Status and health |
| `docker compose logs -f backend` | Follow the API logs |
| `docker compose exec backend php artisan <cmd>` | Run Artisan in the container |
| `docker compose exec backend composer <cmd>` | Run Composer in the container |
| `docker compose exec backend php artisan test` | Run the test suite in the container |
| `docker compose restart backend` | Restart the API (e.g. after editing `.env`) |
| `docker compose down` | Stop everything. **Data volumes are kept** |

Never run `docker compose down -v` in normal development: `-v` deletes the database volume.

The MySQL init script `docker/mysql/init/01-create-testing-database.sql` creates
`ecocycle_testing` on the first start. If your volume predates it, create it once:
`docker compose exec mysql mysql -uroot -proot123 -e "CREATE DATABASE IF NOT EXISTS ecocycle_testing"`.

### Running Laravel on the host instead

Start only the services, then use your local PHP 8.2+:

```bash
docker compose up -d mysql phpmyadmin mailpit
cd backend
composer install
php artisan migrate --seed
php artisan serve --port=8080
php artisan reverb:start --port=8085   # second terminal: live notifications
```

`backend/.env` is written for this case (`DB_PORT=3307`, `MAIL_HOST=127.0.0.1`). Inside the
container, `docker-compose.yml` overrides `DB_HOST=mysql`, `DB_PORT=3306` and `MAIL_HOST=mailpit`,
so the same `.env` works both ways. Don't run both at once: they share port 8080.

## Development accounts

With `APP_ENV=local`, `php artisan db:seed` creates one verified test account per role:
`admin@`, `manager@`, `agent@` and `resident@ecocycle.test`. Set `DEV_SEED_PASSWORD` in `.env`
first; if it's blank a random password is generated and printed once.

```bash
docker compose exec backend php artisan db:seed --class=DevelopmentUserSeeder
```

The seeder refuses to run outside `APP_ENV=local` and never resets existing passwords.

**First Super Admin** (any environment): set `SUPER_ADMIN_EMAIL` and `SUPER_ADMIN_PASSWORD`
(12+ characters), run `php artisan db:seed --class=SuperAdminSeeder`, then remove the password
from `.env`. Registration can never create an administrator.

## Authentication

**One approach: Sanctum personal access tokens (Bearer).** It works the same for the React app
and for future mobile clients, and needs no cookies, CSRF tokens or shared domains.
Cookie-based SPA authentication (`SANCTUM_STATEFUL_DOMAINS`) is deliberately not used.

- `register` / `login` / `refresh` return a token. Send it as `Authorization: Bearer <token>`.
- Tokens expire after 24 hours, or 7 days with `remember: true`; they are stored hashed.
- `logout` revokes the current token; `logout-all` revokes every device; `GET /auth/tokens`
  lists sessions and `DELETE /auth/tokens/{id}` revokes one.
- Password reset and password change sign out other devices. Suspending a user signs them out everywhere.

**Token handling in the React app** (`frontend/src/auth.jsx`): the token lives in memory and
`sessionStorage`. It survives a page refresh and disappears when the tab closes. It is never
written to `localStorage`, where it would persist indefinitely and be readable by any script on
the origin. Keeping the app free of XSS (no `dangerouslySetInnerHTML` with user content, a strict
CSP in production) is what protects the token. If persistent "remember me across browser restarts"
is needed later, switch to Sanctum's cookie mode with httpOnly cookies rather than storing tokens.

### Email verification policy

New accounts receive a verification email. Unverified users **can** sign in, see their profile
and dashboard, browse waste categories and request a new link. Routes for creating or managing
anything (pickups, rewards, administration, ...) require a verified email and answer
`403 "Your email address is not verified."` otherwise.

The link opens the React page `/verify-email?id=&hash=&expires=&signature=`, which calls
`GET /api/v1/auth/email/verify/{id}/{hash}?expires=&signature=`. The URL is signed (relative
signature: valid whichever host serves the API), expires after 60 minutes (`VERIFICATION_LINK_TTL`),
and only matches the account's current email. It works without being signed in, so users can
open it on another device. Verifying sends the Welcome email once.

### Password reset

`POST /auth/forgot-password` always gives the same answer, whether or not the email exists.
The email links to the React page `/reset-password?token=&email=`, which posts to
`POST /auth/reset-password`. Reset tokens are stored hashed, expire after 60 minutes, work once,
and only one email per address is sent per minute.

## Roles and permissions

Normalized tables: `roles`, `permissions`, `role_user`, `permission_role`. Permissions are
checked by route middleware (`permission:a|b`) **and** by policies (`app/Policies`), never only
in the frontend.

| Role | Level | Permissions |
| --- | --- | --- |
| Super Admin | 100 | Everything, including `admins.manage`, `settings.manage`, `analytics.view-platform` |
| Admin | 80 | `users.view`, `users.manage`, `roles.assign`, `waste-categories.manage`, `pickups.manage`, `recycling-centers.manage`, `reports.view`, `dashboard.view-system`, `profile.manage` |
| Recycling Center Manager | 40 | `profile.manage`, `recycling-center.manage-own`, `incoming-waste.view`, `recycling.record`, `processing.update-status`, `recycling-records.view` |
| Collection Agent | 30 | `profile.manage`, `pickups.view-assigned`, `collections.update-status`, `measurements.record`, `evidence.upload`, `routes.view-assigned` |
| Resident | 10 | `profile.manage`, `pickups.create`, `collections.view-own`, `rewards.view-own`, `impact.view-own`, `feedback.create` |

Hierarchy rules (`UserPolicy`): you manage only users below your own level, grant only roles
below your own, and never change your own roles or status. Managing or granting administrators
needs `admins.manage` (Super Admin). Every self-registered account is a Resident; a `role` field
in the request is ignored.

To add a permission: add a case to `app/Enums/PermissionSlug.php`, grant it in
`database/seeders/RolePermissionSeeder.php`, run `php artisan db:seed --class=RolePermissionSeeder`,
and protect the route with `->middleware('permission:your.permission')` or a policy.

## Email

All mail goes through Laravel Notifications in `app/Notifications` and, locally, to Mailpit:

| Template | Sent when |
| --- | --- |
| `VerifyEmailNotification` | On registration, and on request |
| `WelcomeNotification` | Once, when the email is verified |
| `ResetPasswordNotification` | On forgot-password |
| `PickupRequestConfirmedNotification` | Template for the pickup module |
| `PickupAssignedNotification` | Template for the pickup module |
| `PickupCompletedNotification` | Template for the pickup module |

**Mail transport** is set only by `MAIL_*` in `backend/.env` (Docker no longer overrides it):

- **Mailpit** (default in `.env.example`): `MAIL_HOST=mailpit` (Laravel in Docker) or `127.0.0.1`
  (Laravel on the host), `MAIL_PORT=1025`. Nothing leaves your machine; read mail at `http://127.0.0.1:8025`.
- **Gmail** (real delivery): `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_USERNAME` and
  `MAIL_FROM_ADDRESS` = the Gmail address, `MAIL_PASSWORD` = a Google App Password (no spaces).
  Gmail sends at most about 500 emails a day and always uses the account address as the sender.

After changing mail settings, run `docker compose restart backend`, then check delivery with
`docker compose exec backend php artisan app:send-test-email you@example.com`.
The test suite always uses Laravel's in-memory mailer, so tests never send real email.

`EmailService` logs send failures instead of throwing, so a mail outage can't break registration.
Emails are sent synchronously for now. Add `implements ShouldQueue` plus a queue worker
(or Horizon with Redis) when volume grows.

## Testing

```bash
cd backend && php artisan test                       # host (uses MySQL on 127.0.0.1:3307)
docker compose exec backend php artisan test         # or inside the container
```

Tests use the `ecocycle_testing` database (never your dev data) and Laravel's fake mailer.
Coverage: registration, duplicates, validation, login, failed login, rate limits, logout and
token revocation, current user, profile and password change, sessions, email verification
(valid, tampered, expired, reused and changed-email links), forgot/reset password (hashed,
single-use, expiring tokens, no account enumeration), the full role/permission matrix,
hierarchy rules, CORS and every email template.

## Architecture

```text
app/
├── Enums/                  RoleSlug, PermissionSlug, UserStatus, WasteUnit
├── Exceptions/             ApiException, ApiExceptionRenderer (one JSON error format)
├── Http/
│   ├── Controllers/API/    Auth, EmailVerification, Password, Profile, Token, Role, User, ...
│   ├── Middleware/         ForceJsonResponse, SecurityHeaders, EnsureUserIsActive,
│   │                       EnsureUserHasRole (role:), EnsureUserHasPermission (permission:)
│   ├── Requests/           Form Request validation (Auth/, Profile/, User/, WasteCategory/)
│   ├── Resources/          API Resources: the only fields that leave the server
│   └── Responses/          ApiResponse: { success, message, data, meta }
├── Models/                 27 Eloquent models (see database-relationships.md at the repo root)
│   └── Concerns/           RecordsAudit: automatic audit_logs entries
├── Notifications/          Email templates
├── Policies/               UserPolicy (role hierarchy), WasteCategoryPolicy
└── Services/               AuthService, EmailService, RoleService, UserService,
                            WasteBankService, RewardService, CollectionAgentService, ...
config/ecocycle.php         Token lifetimes, rate limits, frontend URLs, pagination
routes/api.php              /api/v1 routes, grouped by access level
docker/                     backend Dockerfile + entrypoint, MySQL init script (project root)
```

## Production checklist

```text
APP_ENV=production   APP_DEBUG=false   LOG_LEVEL=warning
APP_URL / FRONTEND_APP_URL / FRONTEND_URLS = your https domains
DB_USERNAME / DB_PASSWORD = a dedicated user with a strong password (never root/root123)
MAIL_* = a real SMTP provider
```

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache
```

The Docker backend image here is a development image (`php artisan serve`). Production should
use PHP-FPM behind Nginx. In production, passwords must also pass the breached-password check.

## Ready for what comes next

- **Redis / Horizon**: switch `CACHE_STORE` and `QUEUE_CONNECTION` to `redis`, queue the notifications.
- **Python/FastAPI, AI/ML**: call this API with a service account token.
- **GIS**: `addresses` stores latitude/longitude with an index.
- **Docker**: `/api/v1/health` returns 503 when the database is down; the compose health check uses it.
