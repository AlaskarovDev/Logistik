# QS Logistics

ERP-agnostic platform for distribution companies: **RMS** (route planning and
delivery), **WMS** (warehouse), **Fleet**, a **driver / warehouse mobile app**
and **ERP integration** (REST API, webhooks, Excel; Logo and 1C connectors).
Each module is licensed separately per company (tenant).

| | |
|---|---|
| Backend | Laravel 13, PHP 8.3 |
| Admin UI | Filament 5 (`/app` = company workspace, `/platform` = vendor console) |
| DB | PostgreSQL 16 (SQLite for local tests) |
| Queue / cache | Redis |
| Auth | Sessions + TOTP 2FA (web), Sanctum tokens (mobile / API) |
| RBAC | spatie/laravel-permission in "teams" mode (roles per tenant) |
| Audit | spatie/laravel-activitylog, append-only, tenant-scoped |

## Modules

| Module | Highlights |
|---|---|
| Core | Tenants & licences (platform panel), users, roles/permission matrix, TOTP 2FA, audit log, company settings, catalog (warehouses, customers, items + units, reason codes) |
| RMS | Orders (state machine, ERP lock), planning board (VROOM: capacity kg/m³, time windows, shifts; heuristic fallback), zones (polygon editor, auto-assignment), trips (map, ETA, re-sequencing, print), live tracking, POD (signature/photos/geofence), COD + cash handover, reports, public tracking link |
| WMS | Bins (generator, walk sequence, pick faces), lots/expiry, stock ledger, receiving/ASN with tolerance, directed put-away, trip-driven picking (FEFO, sort-to-order), dock loading scan, cycle counts (blind), min/max replenishment |
| Fleet | Fuel (full-tank consumption vs norm), documents & expiry alerts, preventive maintenance, work orders, driver DVIR checklist → auto work order |
| Mobile | `qs-driver-app` (Flutter): driver mode (offline queue, background GPS, POD, payments, inspections, fuel) and warehouse scanner mode |
| Integrations | REST API `/api/v1` (+ OpenAPI at `/docs/api`), signed webhooks, idempotency, Excel/CSV import, Logo (MSSQL) and 1C (OData) connectors |

Docs: [`docs/TEST_GUIDE.md`](docs/TEST_GUIDE.md) (test scenarios, AZ), [`docs/integrations.md`](docs/integrations.md),
[`docs/mobile-api.md`](docs/mobile-api.md), [`docs/1c/`](docs/1c).

## Local development

```bash
composer install
cp .env.example .env        # then set DB_CONNECTION=sqlite, APP_ENV=local, APP_DEBUG=true
php artisan key:generate
php artisan migrate --seed  # prints the generated admin passwords
php artisan serve
php artisan test
```

## Architecture rules

* **Tenant isolation.** Tenant-owned models use `App\Support\Tenancy\BelongsToTenant`.
  The global scope is fail-closed: without an active tenant a query returns no rows.
  `tenant_id` is stamped automatically and can never be changed.
* **Permissions.** Defined only in `App\Support\Permissions` (`<resource>.<action>`),
  grouped by module (`App\Support\Modules`). A permission of a module the tenant is
  not licensed for is always denied. Run `php artisan permissions:sync` after edits.
* **Filament resources** in the tenant panel extend `App\Filament\Support\TenantResource`,
  which maps every Filament ability to a catalog permission and denies anything unmapped.
* **ERP-specific code** never lives in the core: ERPs talk to the public API or
  through connectors (`app/Integrations`).

## Deployment

Pushing to `main` runs the test suite (SQLite + PostgreSQL) and, when green,
deploys to the server via `scripts/deploy.sh` (build image, backup DB, migrate,
restart). Manual deploy on the server: `cd /opt/qs-logistics && ./scripts/deploy.sh`.

The stack (`docker-compose.yml`) binds only to `127.0.0.1`; the host nginx
terminates TLS (`docker/nginx-host.conf`). Daily DB backups: `scripts/backup.sh`
(14-day retention, `/var/backups/qs-logistics`).
