# EcoCycle database setup

MySQL 8.0 runs in Docker (`docker-compose.yml`, project root). Schema:
[database-architecture.md](database-architecture.md) · relationships: [database-relationships.md](database-relationships.md).

## Configuration

`backend/.env` (git-ignored; `backend/.env.example` is the template):

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3307          # Docker MySQL, published on the host
DB_DATABASE=ecocycle
DB_USERNAME=root
DB_PASSWORD=root123   # development only
```

Inside the `backend` container, `docker-compose.yml` overrides `DB_HOST=mysql` and
`DB_PORT=3306` (service name and internal port), so one `.env` works both ways.

The test suite uses a separate database, `ecocycle_testing` (set in `phpunit.xml`), created
by `docker/mysql/init/01-create-testing-database.sql` on MySQL's first start.

Never use `root` / `root123` outside development. In production, create a dedicated user with
only the privileges the app needs, and keep its password out of the repository.

## First-time setup

```bash
docker compose up -d                  # MySQL, phpMyAdmin, Mailpit and the API
docker compose ps                     # wait for ecocycle-mysql to show "healthy"
```

The backend container runs `php artisan migrate --force` and `php artisan db:seed --force`
on every start, both safe to repeat. To do it by hand from the host:

```bash
cd backend
php artisan migrate:status    # what has run
php artisan migrate           # apply pending migrations
php artisan db:seed           # reference data (+ sample data when APP_ENV=local)
php artisan migrate:status    # everything should now show "Ran"
```

Inside the container instead: `docker compose exec backend php artisan migrate` and so on.

## Seeders

`php artisan db:seed` runs `DatabaseSeeder`:

| Seeder | Runs | Creates |
| --- | --- | --- |
| `RolePermissionSeeder` | always | 5 roles, 29 permissions, role → permission grants |
| `WasteCategorySeeder` | always | Plastic, Paper, Glass, Metal, Organic, Electronic, Textile, Hazardous, General Waste |
| `WasteItemSeeder` | always | 20 common items with indicative BDT prices |
| `SuperAdminSeeder` | always | a Super Admin, only if `SUPER_ADMIN_EMAIL` and `SUPER_ADMIN_PASSWORD` are set |
| `DevelopmentUserSeeder` | `APP_ENV=local` only | one account per role, plus extra residents/agents (`*@ecocycle.test`) |
| `DevelopmentDataSeeder` | `APP_ENV=local` only | addresses, 2 collectors, 4 vehicles, 3 recycling centres, 8 smart bins with 48 readings, 5 collection requests (3 completed with tracking, recycling records, rewards and waste-bank deposits), 2 organisations, 3 cleanup events, reports, a complaint, notifications |

Every seeder is **repeatable**: rows are matched on natural keys (slugs, codes, registration
numbers, titles), so re-running updates instead of duplicating, and reward/bank ledger entries
are written only if missing. Run a single one with `php artisan db:seed --class=WasteItemSeeder`.

Development account password: `DEV_SEED_PASSWORD` in `.env`. If it is blank, a random password
is generated and printed once when the accounts are first created. Existing accounts are never
changed. The sample data contains no real people, addresses or credentials.

## Rules for changing the schema

- **Add a new migration** for every change. Never edit a migration that has already run on a
  shared or production database.
- **Do not run `migrate:fresh` or `db:wipe`** on a database whose data matters: they drop every
  table. Use them only on throwaway databases (the test suite does this automatically).
- Back up first when a migration drops or reshapes columns:
  `docker exec ecocycle-mysql mysqldump -uroot -proot123 --single-transaction ecocycle > backup.sql`
- Every migration has a working `down()`; `php artisan migrate:rollback` undoes the last batch.
- Status values are strings validated by PHP enums, so adding a state needs no migration:
  add the case to the enum in `app/Enums`.
- Keep index names under MySQL's 64-character limit (pass a name to `index()` when needed).
- After changing tables, refresh the table reference in `database-architecture.md`:
  `python docs/tools/gen_schema_doc.py docs/tables.tmp.md`, run from `backend/` (reads the live schema through Docker).

## Backup and restore

```bash
# Backup
docker exec ecocycle-mysql mysqldump -uroot -proot123 --single-transaction --routines ecocycle > ecocycle.sql
# Restore (replaces the current data)
docker exec -i ecocycle-mysql mysql -uroot -proot123 ecocycle < ecocycle.sql
```

Data lives in the `mysql-data` Docker volume and survives `docker compose down` and restarts.
`docker compose down -v` deletes the volume, so never use `-v` in normal development.

## Tests

```bash
cd backend && php artisan test     # or: docker compose exec backend php artisan test
```

`tests/Feature/Database/` covers relationships, address ownership, the waste catalogue, the
collection flow, vehicle assignment history, recycling transactions, waste-bank and reward
ledgers, notifications, audit logging, unique and foreign-key constraints, and that the full
seed is repeatable and its ledgers balance.

## Inspecting the data

- phpMyAdmin: <http://127.0.0.1:8081> (`root` / `root123`)
- CLI: `docker exec -it ecocycle-mysql mysql -uroot -proot123 ecocycle`
- Tinker: `docker compose exec backend php artisan tinker`, then e.g.
  `App\Models\User::where('email','resident@ecocycle.test')->first()->rewardPointsBalance()`
