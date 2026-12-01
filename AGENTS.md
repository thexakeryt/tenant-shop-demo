# AGENTS.md — instructions for AI coding agents

You are working on **tenant-shop-demo**: a small Laravel 11 app where every shop gets its own database
(provisioned by a queued job), and orders reserve stock through a ledger with a strict order workflow.
Read this file fully before changing code. Humans: the README explains the *why*; this file is the *how*.

## Project map
- `app/Models/Shop.php` — central registry of shops (`ShopStatus`: pending → provisioning → ready | failed).
- `app/Models/Tenant/*` — tenant models, always `$connection = 'tenant'`: Product, Variant, Order, OrderLine,
  StateChange (`order_state_history`), StockMovement, IdempotencyKey.
- `app/Domain/*` — pure domain: `OrderState` / `PaymentState` enums with transitions **as data**
  (trait `TransitionsAsData`), `Reservation` value object, exceptions with named constructors
  (`InvalidOrderTransition::create`, `InsufficientStock::forVariant`).
- `app/Services/TenantDatabase.php` — create / connect / migrate / drop a tenant DB (`tenancy.driver`: sqlite | mysql).
- `app/Services/StockLedger.php` — the **only** writer of stock; `audit()` reconciles stock with movements.
- `app/Services/OrderWorkflow.php` — the **only** writer of `state` / `payment_state`.
- `app/Services/OrderPlacement.php` — places an order (validation result in, reservation + idempotency out).
- `app/Http/Controllers/*`, `routes/api.php` — thin API: `POST /api/shops`, `POST /api/shops/{shop}/orders`.
- `app/Jobs/ProvisionShop.php` — atomic claim, `ShouldBeUnique`, ends in `ready` or `failed`.
- `app/Console/Commands/*` — `orders:release-expired` (every minute), `stock:audit` (hourly), see `routes/console.php`.
- `config/tenancy.php`, `config/shop.php` — tenancy driver/paths, card hold minutes.
- `database/migrations` — central schema only; `database/migrations/tenant` — tenant schema only.
- `tests/Unit`, `tests/Feature`, `tests/Architecture`, `tests/Concurrency`; helper `tests/Concerns/UsesTenantDatabase.php`.

## Setup & commands
```bash
composer install && cp .env.example .env && php artisan key:generate && php artisan migrate
php artisan db:seed                         # optional demo shop with products
php artisan test                            # must be green before every commit
php artisan test --testsuite=Architecture   # guardrails only (fast)
php artisan test --group=concurrency        # needs MySQL: TENANCY_DRIVER=mysql DB_CONNECTION=mysql …
vendor/bin/pint                             # format; CI runs `vendor/bin/pint --test`
```
Requires PHP 8.2+ with `pdo_sqlite` (default driver). Never commit `.env` or `storage/tenants/*`.

## Rules (enforced by tests — never weaken or delete a test to make a change pass)
| Rule | Enforced by |
|---|---|
| Stock changes only through `StockLedger` (ledger row, transaction, row lock, never clamp to 0) | `ArchitectureTest`, `stock:audit` |
| `state` / `payment_state` change only through `OrderWorkflow` (locked row, history row, log entry) | `ArchitectureTest`, `OrderWorkflowTest` |
| Transitions live only in the enum `NEXT` maps — no `if ($state === …)` shortcuts elsewhere | `WorkflowAsDataTest` |
| Tenant data only via the `tenant` connection after `TenantDatabase::connect($shop)`; never query tenant tables from central code | `ArchitectureTest` |
| Controllers stay thin: no `DB::table`, no domain logic | `ArchitectureTest` |
| Every `app/` file starts with `declare(strict_types=1);` | `ArchitectureTest`, Pint |
| Money is integer cents (`*_cents`), never float | `OrderApiTest` |
| `ProvisionShop` is idempotent, unique per shop, and ends in `ready` or `failed` | `ProvisionShopTest` |
| Only one process can take the last unit | `LastUnitRaceTest` (MySQL CI job) |

If a rule really must change: change the rule, its test and this file in the same commit, and explain why.

## Typical tasks
- **New order state:** add the enum case + its `NEXT` entry (final states map to `[]`), decide `holdsStock()`,
  extend `WorkflowAsDataTest`. Never set `state` directly.
- **New tenant table:** new migration in `database/migrations/tenant` only, model in `app/Models/Tenant`
  with `$connection = 'tenant'`, feature test using `UsesTenantDatabase`.
- **New endpoint:** validation in the controller, logic in a service, feature tests for success,
  validation error and the not-ready-shop case (409).
- **Stock-related change:** go through `StockLedger`; add a test that `stock:audit` still reports no drift.

## Integrating into an existing Laravel app
1. Copy `app/Domain`, `app/Services`, `app/Jobs/ProvisionShop.php`, `app/Models/Shop.php`, `app/Models/Tenant`,
   `app/Console/Commands`, `config/tenancy.php`, `config/shop.php`, the shops migration and `database/migrations/tenant`.
   Adjust namespaces if the host app does not use `App\`.
2. If the host already has a shop/tenant model, map it instead of copying `Shop`: it needs `id`, `slug`/subdomain
   and a status column; keep `ProvisionShop`'s atomic claim (`UPDATE … WHERE status IN (pending, failed)`).
3. Production DB: set `TENANCY_DRIVER=mysql` and `TENANCY_SERVER_CONNECTION` to a connection whose user may
   `CREATE`/`DROP DATABASE`. SQLite is for local/demo only (row locks are no-ops there).
4. Queue: use a real queue (`QUEUE_CONNECTION=database|redis`) and a running worker, otherwise shops stay `pending`.
5. Scheduler: register the two commands from `routes/console.php` and run `php artisan schedule:work` (or cron).
6. Copy the tests (`tests/Concerns`, `tests/Support`, `tests/Architecture`, the relevant feature tests) and run them in the host CI;
   update the paths in `ArchitectureTest` if the host uses a different folder layout.
7. Run `php artisan test` and `php artisan stock:audit` — both must be clean before merging.

## Conventions
- Small, logical commits with a clear message; one concern per commit.
- Every change ships with tests: unit for pure domain logic, feature for DB/HTTP.
- No new composer packages without asking the maintainer.
- No secrets, real customer data, hostnames or IPs in the repo.
- When unsure about a business rule, stop and ask instead of guessing.
