# EcoCycle API (Laravel backend)

REST API for the EcoCycle Smart Waste Management & Recycling Platform.
Laravel 12 · PHP 8.2+ · MySQL/MariaDB · Laravel Sanctum (Bearer tokens).

- API reference: [docs/API.md](docs/API.md)
- OpenAPI 3.1 spec: [docs/openapi.yaml](docs/openapi.yaml)

## Requirements

- PHP 8.2 or newer, with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `curl`
- Composer 2
- MySQL 8 or MariaDB 10.4+ (XAMPP works)

## First-time setup

```bash
cd backend
composer install                 # install PHP dependencies
cp .env.example .env             # then edit DB_* to match your MySQL server
php artisan key:generate         # create APP_KEY (encrypts sessions/cookies)
```

Create the databases (once). `ecocycle_testing` is used only by the test suite:

```sql
CREATE DATABASE ecocycle CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE ecocycle_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

With XAMPP: `C:\xampp\mysql\bin\mysql.exe -uroot -e "CREATE DATABASE ..."`.

```bash
php artisan migrate --seed       # create tables; seed roles, permissions, waste categories
php artisan serve                # http://127.0.0.1:8000
```

Check it: `curl http://127.0.0.1:8000/api/v1/health` should return
`{"success":true,"message":"EcoCycle API is running","database":"connected",...}`.

If port 8000 is taken, use `php artisan serve --port=8010` and update `APP_URL`.

### Creating the first Super Admin

Registration only ever creates **Residents**. To get an administrator, set these in `.env`
(the password must be at least 12 characters), then seed:

```bash
SUPER_ADMIN_EMAIL=you@example.com
SUPER_ADMIN_PASSWORD=a-long-unique-password

php artisan db:seed --class=SuperAdminSeeder
```

Remove `SUPER_ADMIN_PASSWORD` from `.env` afterwards. The Super Admin can then promote
other users with `PUT /api/v1/users/{id}/roles`.

## Everyday commands

| Command | What it does |
|---|---|
| `php artisan serve` | Start the dev server |
| `php artisan test` | Run the test suite (MySQL, `ecocycle_testing`) |
| `php artisan migrate` | Apply new migrations |
| `php artisan migrate:fresh --seed` | **Drop all tables**, re-create and re-seed (dev only) |
| `php artisan db:seed` | Re-run seeders (safe: they update rather than duplicate) |
| `php artisan route:list --path=api` | List API routes |
| `./vendor/bin/pint` | Format code (Laravel style) |
| `php artisan schedule:work` | Run scheduled jobs locally (prunes expired tokens daily) |

## Architecture

```
app/
├── Enums/                  RoleSlug, PermissionSlug, UserStatus, WasteUnit
├── Exceptions/             ApiException (safe client errors), ApiExceptionRenderer (JSON errors)
├── Http/
│   ├── Controllers/API/    Thin controllers: validate → call service → return resource
│   ├── Middleware/         ForceJsonResponse, SecurityHeaders, EnsureUserIsActive,
│   │                       EnsureUserHasRole (role:), EnsureUserHasPermission (permission:)
│   ├── Requests/           Form Request validation per endpoint
│   ├── Resources/          API Resources: the only fields that leave the server
│   └── Responses/          ApiResponse: the single response envelope
├── Models/                 User, Role, Permission, Address, WasteCategory
└── Services/               Business logic (AuthService, UserService, ...)
config/ecocycle.php         App settings (token TTLs, rate limits, CORS origins, pagination)
routes/api.php              All /api/v1 routes
```

Every response uses one envelope: `{ "success", "message", "data", "meta" }`; errors carry
`errors` for field validation messages. See [docs/API.md](docs/API.md).

### Roles and permissions

| Role (slug) | Level | Notes |
|---|---|---|
| `super_admin` | 100 | Passes every permission check |
| `admin` | 80 | Manages users, assigns roles below admin, manages waste categories |
| `recycling_center_manager` | 40 | Permissions arrive with the recycling-center module |
| `collection_agent` | 30 | Permissions arrive with the pickup module |
| `resident` | 10 | Default for every self-registered account |

Rules enforced in `UserService`: you can only manage users whose highest role is below
yours, only grant roles below yours, and never change your own roles or status. Suspending
a user revokes all their tokens.

To add a permission: add a case to `app/Enums/PermissionSlug.php`, grant it in
`database/seeders/RolePermissionSeeder.php`, run `php artisan db:seed --class=RolePermissionSeeder`,
and protect routes with `->middleware('permission:your.permission')`.

### Module status

| Module | Status |
|---|---|
| health, auth, users, waste-categories, dashboard | Implemented and tested |
| pickup-requests, collection-agents, recycling-centers, recycling-records, rewards, notifications, feedback | Routes reserved; return `501 Not Implemented` until built |

## Environments

`.env` is git-ignored; `.env.example` documents every variable. For **production** set:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.your-domain
LOG_LEVEL=warning
FRONTEND_URLS=https://your-frontend-domain
DB_USERNAME=<dedicated user, not root>
DB_PASSWORD=<strong password>
```

then deploy with:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache
```

In production, passwords must also pass the "not found in data breaches" check
(`Password::uncompromised()`, see `AppServiceProvider`).

## Ready for what comes next

- **React**: CORS allows the origins in `FRONTEND_URLS`; send `Authorization: Bearer <token>`.
- **Redis / Horizon**: switch `CACHE_STORE` and `QUEUE_CONNECTION` to `redis`, then add Horizon.
- **Python/FastAPI, AI/ML**: call this API with a service account token, or share queues.
- **GIS**: `addresses` already stores latitude/longitude with an index.
- **Docker**: `GET /api/v1/health` returns 503 when the database is down, for container health checks.
