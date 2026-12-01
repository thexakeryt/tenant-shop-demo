# Tenant Shop Demo — multi-tenant shop core (Laravel 11)

Every shop gets its **own database**, provisioned by a queued job; orders move through a workflow defined
as data, and stock changes only through an append-only ledger. It is inspired by a multi-tenant shop builder
I built and run in production (SPHERA), but written from scratch for this demo. Author: **Kirill Postnyi**.

## Setup & Run

```bash
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate --seed     # central DB + a ready "demo" shop with stock
php artisan test               # the MySQL-only concurrency test skips itself on SQLite
vendor/bin/pint --test
php artisan serve &
curl -X POST localhost:8000/api/shops/1/orders -H 'Content-Type: application/json' -H 'Idempotency-Key: k1' \
  -d '{"customer_name":"Ann","customer_email":"ann@example.com","payment_method":"card","lines":[{"variant_id":1,"quantity":2}]}'
```

Requires PHP 8.2+ with `pdo_sqlite`. `TENANCY_DRIVER=mysql` switches tenants to one MySQL schema per shop.

## What is inside

| Part | Where |
|---|---|
| Tenant DB per shop (SQLite file / MySQL schema) | `app/Services/TenantDatabase.php`, `database/migrations/tenant` |
| Provisioning job | `app/Jobs/ProvisionShop.php` |
| Order workflow as data, history, logging | `app/Domain/{OrderState,PaymentState,TransitionsAsData}.php`, `app/Services/OrderWorkflow.php` |
| Stock ledger, reservation, audit | `app/Services/StockLedger.php`, `app/Domain/Reservation.php`, `stock:audit` |
| API with idempotency keys | `POST /api/shops`, `POST /api/shops/{shop}/orders` (`OrderController`, `OrderPlacement`) |
| Expiring card holds | `orders:release-expired`, scheduled every minute (`routes/console.php`) |
| Guardrails | `tests/Architecture`, `tests/Concurrency`, `.github/workflows/tests.yml` |

## Approach / Decisions / Tests

**Tenancy & provisioning.** Database per tenant: strong isolation, per-shop backup/delete, no `tenant_id` on
every query. `ProvisionShop` claims the shop with one conditional `UPDATE … WHERE status IN (pending, failed)`
and is `ShouldBeUnique`, so two workers never provision the same shop; on failure it drops what it created and
marks the shop `failed`. *Tests:* create + migrate, rerun keeps data, failure cleanup, second run is a no-op, isolation.

**Order workflow as data.** `OrderState` and `PaymentState` are backed enums with a `NEXT` map. One rule —
"is the target listed for the current state?" — rejects skipped, repeated, out-of-order and after-final moves.
`OrderWorkflow` runs every move in one tenant transaction with the order row locked and re-checks the move on
that row; it writes an `order_state_history` row and syncs stock in the same transaction, so a rejected or
failing move changes nothing. Successful moves are logged (`info`), rejected ones too (`error`, with the
exception; its typed fields come from `InvalidOrderTransition::create(...)`). *Tests:* data provider over bad
moves, table completeness, history, rollback, stale model, log records via a PSR-3 fake logger.

**Stock ledger.** Stock lives only on variants (a simple product has one variant). `StockLedger` is the only
writer: each change is a `stock_movements` row, all lines or none, never clamped, idempotent via `stock_held`.
Rows are locked in variant-id order (`Reservation`) to avoid deadlocks. `stock:audit` checks the invariants:
stock = sum of ledger deltas, ≥ 0, and each order's net movement matches whether its state holds stock.

**API.** Money is integer cents. `Idempotency-Key`: same key + same payload replays the stored 201 response
(same order, no second reservation); same key + different payload → 409. Key and order commit in one
transaction; the unique key makes a concurrent duplicate roll back and replay.

**Expiring holds.** Unpaid card orders older than `shop.card_hold_minutes` (30) move to payment `failed`,
which releases stock. A payment that lands meanwhile wins: `paid → failed` is not in the table.
*Tests* use `Carbon::setTestNow` (boundary, rerun is a no-op, paid and invoice orders untouched).

## Problems found & fixed during review

| Symptom | Impact | Fix (each with a regression test, red first) |
|---|---|---|
| Reopening a cancelled order reserved with `max(0, stock - qty)` | silent oversell | reserve is always strict; reopen throws, order stays cancelled |
| Status update and stock sync ran separately, unlocked, on the caller's model | status changed although reservation failed; a stale model could skip states | one transaction, order row locked, move re-checked on the locked row |
| Two provisioning runs could start for one shop | double create/migrate, flapping status | atomic conditional claim + `ShouldBeUnique` |
| Prices and totals as floats/decimals | rounding errors in totals | integer `*_cents` columns end to end |
| Order line without a variant for a product with variants | stock bypassed (stock lives on variants) | lines must name a variant (422 otherwise) |
| Two orders racing for the last unit deadlocked on MySQL (found by the CI race test, invisible on SQLite) | one checkout failed with a 500 instead of a clean "out of stock" | `OrderPlacement` locks the variants first, in id order, before inserting lines (the FK check took a shared lock that `reserve()` then tried to upgrade) |

## Quality assurance

- PHPUnit suites Unit, Feature and **Architecture**: scans `app/` — only `StockLedger` writes `stock`, only
  `OrderWorkflow` writes `state`/`payment_state`, controllers never call `DB::table`, every file declares
  `strict_types`, tenant models use the `tenant` connection; a self-test proves the patterns catch violations.
- **Concurrency** group: two real PHP processes (`proc_open`) reserve the last unit at the same instant;
  exactly one wins, stock ends at 0, the audit is clean. Runs in the CI job `concurrency` against a MySQL 8
  service (`--fail-on-skipped`); skipped on SQLite, where writes are serialised and a race proves nothing.
- Laravel Pint (strict types) and GitHub Actions on PHP 8.3 / 8.4.

## Known limitations

- A shop stuck in `provisioning` after a worker crash is not reclaimed automatically.
- Architecture rules are text patterns: a tripwire for accidental violations, not a proof.
- Idempotency keys are never pruned; a request that failed (e.g. 422 out of stock) does not store its key.
- No auth and no payment provider; payment moves exist only in the domain and the expiry command.
- On SQLite `lockForUpdate()` is a no-op; real row locking is exercised only by the MySQL CI job.

## Outlook

Reclaim stale provisioning claims, per-tenant DB users on MySQL, pruning of idempotency keys, an outbox for
state-change events (mail, webhooks), admin endpoints for transitions, PHPStan at a strict level.

## How I work with AI

I use Claude Code as a coding agent. `AGENTS.md` (referenced from `CLAUDE.md`) holds the project map, commands
and invariants; non-trivial changes start in plan mode, I review every diff, run the tests myself and keep
commits small. Review caught real agent mistakes here — the silent stock clamp on reopen, the non-atomic status
change, the double-provisioning race and float money (table above). That is why the invariants are now also
**architecture tests**: neither an agent nor I can break them without CI going red.
