# Premier Samgyupsal – Inventory Management and Stock Alert System

PHP 8.3 · PostgreSQL · plain HTML/CSS/JavaScript · deployable to Railway with the included Dockerfile.

All data lives in PostgreSQL and every user sees the same data. There is no browser database, no JSON-blob state and no demo credentials.

## What is included

| Area | Details |
|---|---|
| Public site | Landing page (original design) with a login modal that authenticates real database users |
| Roles | **Owner** (everything) and **Staff** (view inventory, stock in/out, spoilage, alerts, expiry). Enforced on the server for every API call |
| Dashboard | Overview (cards, 7-day chart, category mix, recent activity, quick actions, DB status), Stock management (CRUD, search, filter, sort), Stock in/out + history, Low-stock alerts, Expiry monitoring, Reports (4 reports, date filter, print, CSV), User accounts, Settings |
| Security | `password_hash`/`password_verify`, session regeneration on login, DB-backed sessions, HttpOnly + SameSite + Secure (production) cookies, CSRF token on every state-changing request, login throttling, prepared statements only, CSP and security headers, spreadsheet-formula-safe CSV |
| Database | 9 relational tables, 3 triggers, 2 functions, 2 stored procedures, a status view, versioned migrations |

## Project structure

```
premier-samgyupsal/
├── public/                  # web root (only this folder is exposed)
│   ├── index.php            # landing page + login modal
│   ├── dashboard.php        # dashboard shell (server-side auth check)
│   ├── health.php           # health check (app + database)
│   ├── router.php           # local dev router for `php -S`
│   ├── api/index.php        # API front controller (all /api/* requests)
│   └── assets/{css,js,images}
├── app/
│   ├── bootstrap.php  routes.php
│   ├── config/        Config.php          (environment / .env)
│   ├── database/      Database.php Migrator.php
│   ├── middleware/    Auth.php            (sessions, CSRF, roles)
│   ├── controllers/   Auth, Dashboard, Inventory, Transaction, Report, User, Setting
│   ├── models/        Inventory, Transaction, Dashboard, Report, User, Activity, Setting
│   └── services/      Router Request Response Validator DbError DbSessionHandler Format HttpException
├── database/
│   ├── migrations/    001_create_tables.sql  002_functions_triggers.sql
│   │                  003_stored_procedures.sql  004_default_settings.sql
│   ├── seeders/       sample_inventory.php   (optional demo data)
│   ├── schema.sql     (snapshot of all migrations)
│   └── verify.sql     (checks the 3/2/2 database objects)
├── scripts/           migrate.php  seed.php
├── docker/            entrypoint.sh  vhost.conf  php.ini
├── tests/api_test.py  (end-to-end API test, 90+ checks)
├── Dockerfile  railway.json  .env.example  .gitignore  composer.json
```

## Environment variables

| Variable | Required | Description |
|---|---|---|
| `DATABASE_URL` | yes | PostgreSQL URL, e.g. `postgresql://user:pass@host:5432/db`. Railway provides it. Add `?sslmode=require` when connecting through Railway's *public* proxy |
| `APP_ENV` | yes | `production` (secure cookies, HSTS) or `development` (plain HTTP on localhost) |
| `INITIAL_OWNER_NAME` | first deploy | Display name of the first owner |
| `INITIAL_OWNER_USERNAME` | first deploy | 3–30 chars: letters, numbers, `. _ -` |
| `INITIAL_OWNER_PASSWORD` | first deploy | 10–72 characters. The owner is created **only if no owner exists**; the password is stored hashed |
| `APP_TIMEZONE` | no | Business timezone, default `Asia/Manila` |
| `DATABASE_SSLMODE` | no | `disable` / `prefer` (default) / `require`, if not set in the URL |
| `SEED_SAMPLE_DATA` | no | `true` loads demo inventory once, only when the inventory is empty |

Railway also sets `PORT`; the container listens on it automatically.

## Run locally

Requirements: PHP 8.3 with `pdo_pgsql`, PostgreSQL 14+.

```bash
createdb premier_samgyupsal
cp .env.example .env            # edit DATABASE_URL and the INITIAL_OWNER_* values
php scripts/migrate.php         # applies migrations + creates the first owner
SEED_SAMPLE_DATA=true php scripts/seed.php    # optional demo data
php -S localhost:8080 -t public public/router.php
```
Open http://localhost:8080, choose **Owner**, and sign in with the `INITIAL_OWNER_*` credentials. Create Staff accounts under *User accounts*.

## Deploy to Railway

1. **Prepare the project.** Make sure `.env` is not committed (it is in `.gitignore`).
2. **Push to GitHub.**
   ```bash
   git init && git add . && git commit -m "Premier Samgyupsal inventory system"
   git branch -M main
   git remote add origin https://github.com/<you>/<repo>.git && git push -u origin main
   ```
3. **Create a Railway project:** *New Project → Deploy from GitHub repo* and pick the repository. Railway finds the `Dockerfile` (and `railway.json`).
4. **Add PostgreSQL:** in the project, *New → Database → Add PostgreSQL*.
5. **Link the app to PostgreSQL:** open the app service → *Variables* → *New Variable* → name `DATABASE_URL`, value `${{ Postgres.DATABASE_URL }}` (use your Postgres service's actual name in the reference).
6. **Set environment variables** on the app service: `APP_ENV=production`, `INITIAL_OWNER_NAME`, `INITIAL_OWNER_USERNAME`, `INITIAL_OWNER_PASSWORD` (optionally `APP_TIMEZONE`, `SEED_SAMPLE_DATA`).
7. **Deploy.** Saving variables triggers a deploy. Railway builds the image and starts the container.
8. **Migrations.** `docker/entrypoint.sh` runs `php scripts/migrate.php` on every start. It applies only new migrations (tracked in `schema_migrations`), never drops data, and refuses to start the app if a migration fails. Check *Deployments → View logs* for:
   ```
   + 001_create_tables applied ... Created initial owner account 'owner' ... Database is ready.
   ```
   On later deploys you will see `already applied` instead. After the first successful start you can delete `INITIAL_OWNER_PASSWORD` from the variables.
9. **Open the site:** app service → *Settings → Networking → Generate Domain*, then open the `*.up.railway.app` URL.
10. **Verify PostgreSQL:** open `https://<your-domain>/health` – expect `{"status":"ok","app":"up","database":"connected","migrations_applied":4}`. Then sign in as owner → *Settings → Database status* shows the server version, response time and the 3 / 2 / 2 database-object counts.

Data persists across redeployments because it lives in the Railway PostgreSQL service, not the app container (sessions are stored in PostgreSQL too, so users stay signed in).

## Testing and verification

**Automated API test** (needs a running app and the owner credentials; creates and cleans its own `ZZ Test …` data):
```bash
BASE_URL=http://localhost:8080 OWNER_USER=owner OWNER_PASS='your-owner-password' python3 tests/api_test.py
```
It covers: owner/staff login, invalid credentials, CSRF, role enforcement (staff blocked from every owner endpoint), inventory CRUD and persistence, duplicates, invalid quantities, stock in/out, negative-stock prevention, spoilage, reconciliation, low-stock/out-of-stock/near-expiry/expired detection, reports + CSV + date filters, archive vs delete, deactivated users and logout.

**Database objects** – run `psql "$DATABASE_URL" -f database/verify.sql`. Expected: `triggers 3 | functions 2 | procedures 2`.

| Object | Purpose | How the app uses it |
|---|---|---|
| `trg_inventory_items_updated_at` (BEFORE UPDATE) | stamps `updated_at` | fires on every item edit/stock change |
| `trg_stock_transactions_validate` (BEFORE INSERT) | rejects bad type, qty ≤ 0, stale balance, overdraw | fires on every ledger insert |
| `trg_inventory_items_audit` (AFTER INSERT/UPDATE/DELETE) | writes old/new JSONB to `inventory_audit_logs` | shown in *Settings → Inventory audit trail* |
| `fn_handle_db_trigger()` | the single function behind all 3 triggers | – |
| `fn_low_stock_count()` | items at/below minimum | dashboard card, sidebar badge, alert count |
| `sp_record_stock_transaction()` | validates, locks, writes ledger, updates quantity, logs activity – atomically | every stock in / out / spoilage / opening stock |
| `sp_reconcile_inventory_count()` | physical count → ADJUSTMENT via procedure 1 + reconciliation record | *Reconcile a physical count* and editing quantity on an item |

Quick manual proof of each object:
```sql
-- trigger 1 + 3: edit an item, then look at the audit row and updated_at
UPDATE inventory_items SET min_level = min_level + 1 WHERE id = 1;
SELECT operation, old_data->>'min_level', new_data->>'min_level' FROM inventory_audit_logs ORDER BY id DESC LIMIT 1;
-- trigger 2: bypass the procedure; the trigger still blocks an overdraw
INSERT INTO stock_transactions (item_id, movement_type, reason_code, quantity, quantity_before, quantity_after, user_id)
VALUES (1, 'OUT', 'USAGE', 100000, (SELECT quantity FROM inventory_items WHERE id = 1), 0, 1);   -- ERROR: Insufficient stock
-- function
SELECT fn_low_stock_count();
-- procedures (user id 1 must exist)
CALL sp_record_stock_transaction(1, 'IN', 2.5, 'DELIVERY', 'test', 'Supplier', NULL, 1, now(), NULL);
CALL sp_reconcile_inventory_count(1, 10, 'manual count', 1, NULL);
```

**Behaviour notes**
- Stock transactions are an append-only ledger (database rules block UPDATE/DELETE). Corrections are `ADJUSTMENT` rows.
- Items with history are **archived** (hidden, history kept); items with no history are deleted.
- Users are **deactivated**, not erased, so transaction history keeps its author. The last active owner and your own account are protected.
- Reconciling a count / changing quantity from the item form is owner-only; staff record normal movements and spoilage.

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Deploy fails, logs show `DATABASE_URL must be a valid postgresql:// connection string` | Variable missing or the reference name is wrong. Re-add `DATABASE_URL = ${{ Postgres.DATABASE_URL }}` (match your Postgres service name) |
| `Waiting for PostgreSQL (attempt n/30)` then exit | Postgres not reachable. Confirm the Postgres service is running and the app is in the same project/environment |
| `SSL` / `no pg_hba.conf entry` errors | Using the public proxy URL without SSL: append `?sslmode=require` or set `DATABASE_SSLMODE=require`. The private `*.railway.internal` URL needs none |
| Nobody can sign in; logs say “No owner account exists” | Set `INITIAL_OWNER_NAME/USERNAME/PASSWORD` (password ≥ 10 chars) and redeploy |
| Login says role does not match | Choose the role that matches the account in the modal |
| Login works locally but not over plain `http` in Docker | `APP_ENV=production` sets Secure cookies (HTTPS only). Use `APP_ENV=development` for local HTTP |
| `/health` returns 503 | App is up but the database is unreachable. Check the Postgres service and `DATABASE_URL` |
| `Migration … failed` | Read the PostgreSQL message in the logs. The failed migration is rolled back; fix and redeploy. Never edit an applied migration – add a new numbered file |
| “Your session expired” toast | CSRF/session expired; refresh the page and sign in again |
| 502 / app not reachable | Ensure the service listens on `$PORT` (the Dockerfile does) and a domain is generated under *Networking* |
| Local: `could not find driver` | Install/enable `pdo_pgsql` (`php -m | grep pdo_pgsql`) |

## Adding a database change later
Create `database/migrations/005_describe_change.sql` (idempotent SQL). It is applied once on the next deploy. Do not create additional triggers, functions or procedures if you must keep the required 3 / 2 / 2.
