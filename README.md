# Tenant Shop Demo — multi-tenant shop core (Laravel 12)

[![tests](https://github.com/thexakeryt/tenant-shop-demo/actions/workflows/tests.yml/badge.svg)](https://github.com/thexakeryt/tenant-shop-demo/actions/workflows/tests.yml) ![PHP 8.3 | 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777bb4) ![Laravel 12](https://img.shields.io/badge/Laravel-12-ff2d20)
![PHPStan level 10](https://img.shields.io/badge/PHPStan-level%2010-2a5ea7) ![coverage 94%](https://img.shields.io/badge/coverage-94%25-brightgreen) [![license MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

Every shop gets its **own database**, provisioned by a queued job; orders move through a workflow defined
as data, and stock changes only through an append-only ledger, so two buyers never both get the last unit.
It is inspired by a multi-tenant shop builder I built and run in production (SPHERA), but written from scratch
for this demo. Author: **Kirill Postnyi**.

**Contents:** [Quick start](#quick-start) · [Try it](#try-it) · [What is inside](#what-is-inside) · [Order workflow](#order-workflow) · [Decisions](#approach--decisions)
· [Problems fixed](#problems-found--fixed-during-review) · [QA](#quality-assurance) · [Limitations](#known-limitations) · [AI](#how-i-work-with-ai)

## Quick start

```bash
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate --seed     # central DB + a ready "demo" shop with stock
php artisan test               # the MySQL-only concurrency test skips itself on SQLite
vendor/bin/pint --test && vendor/bin/phpstan analyse && php artisan serve
```

Requires PHP 8.2+ with `pdo_sqlite`. `TENANCY_DRIVER=mysql` switches tenants to one MySQL schema per shop.

## Try it

Responses are from a real run against the seeded demo shop (variant 2 = "T-shirt / M", 21.90, 3 in stock).

```bash
curl -X POST localhost:8000/api/shops -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Coffee Corner","slug":"coffee"}'
# 202 {"id":2,"slug":"coffee","status":"pending"}   <- a queue worker provisions it

curl -X POST localhost:8000/api/shops/1/orders -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -H 'Idempotency-Key: 7f3c-checkout-1' \
  -d '{"customer_name":"Ann","customer_email":"ann@example.com","payment_method":"card","lines":[{"variant_id":2,"quantity":2}]}'
```

```json
201 {"id":1,"reference":"01M8SFM8XT2MEMPYFGYBN7D1CZ","customer_name":"Ann","customer_email":"ann@example.com",
     "payment_method":"card","state":"placed","payment_state":"pending","total_cents":4380,"stock_held":true,
     "created_at":"2026-12-01T18:59:43.000000Z","updated_at":"2026-12-01T18:59:43.000000Z",
     "lines":[{"id":1,"order_id":1,"variant_id":2,"description":"T-shirt / M","unit_price_cents":2190,"quantity":2, ...}]}
```

| The order request again with ... | Response |
|---|---|
| the same key and body | `201`, identical body (same order, no second reservation) |
| the same key, `quantity: 1` | `409 {"message":"Idempotency-Key was already used with a different request."}` |
| no key, `quantity: 5` | `422 {"message":"Not enough stock for \"T-shirt / M\": 5 requested, 1 available","variant_id":2,"available":1}` |

## What is inside

| Part | Where |
|---|---|
| Tenant DB per shop (SQLite file / MySQL schema) | `app/Services/TenantDatabase.php`, `database/migrations/tenant` |
| Provisioning job | `app/Jobs/ProvisionShop.php` |
| Order workflow as data, history, logging | `app/Domain/{OrderState,PaymentState,TransitionsAsData}.php`, `app/Services/OrderWorkflow.php` |
| Stock ledger, reservation, audit | `app/Services/StockLedger.php`, `app/Domain/Reservation.php`, `stock:audit` |
| API with idempotency keys | `POST /api/shops`, `POST /api/shops/{shop}/orders` (`OrderController`, `OrderPlacement`) |
| Expiring card holds | `orders:release-expired`, scheduled every minute (`routes/console.php`) |

## Order workflow

Fulfilment (`OrderState::NEXT`) and payment (`PaymentState::NEXT`) are independent. The edges are the enum
maps one to one; `ReadmeDiagramTest` fails if diagram and code drift apart. An order holds
stock unless it is `cancelled`/`returned` or its payment is `failed`/`refunded`.

```mermaid
stateDiagram-v2
    direction LR
    [*] --> placed
    placed --> confirmed
    placed --> cancelled
    confirmed --> packed
    confirmed --> cancelled
    packed --> shipped
    packed --> cancelled
    shipped --> delivered
    shipped --> returned
    delivered --> returned
    cancelled --> placed : reopen (strict reserve)
    returned --> [*]
```

```mermaid
stateDiagram-v2
    direction LR
    [*] --> pending
    pending --> paid
    pending --> failed : card hold expired
    paid --> refunded
    failed --> [*]
    refunded --> [*]
```

```mermaid
sequenceDiagram
    participant C as Client
    participant A as API (OrderController, OrderPlacement)
    participant DB as Tenant DB, one transaction
    C->>A: POST /api/shops/{shop}/orders + Idempotency-Key (validated, payload hashed)
    alt key already stored
        A-->>C: same hash: 201 stored response / other hash: 409
    else new key
        A->>DB: lock variants FOR UPDATE (id order)
        A->>DB: insert order + lines, StockLedger::reserve (ledger rows)
        alt not enough stock
            DB-->>A: rollback
            A-->>C: 422 with available quantity
        else reserved
            A->>DB: insert idempotency key, commit
            A-->>C: 201 order
        end
        Note over A,DB: concurrent duplicate key: unique index fails, rollback, replay stored response
    end
```

## Approach / Decisions

- **Database per tenant:** strong isolation, per-shop backup/delete, no `tenant_id` on every query.
  `ProvisionShop` claims the shop with one conditional `UPDATE … WHERE status IN (pending, failed)` and is
  `ShouldBeUnique`; on failure it drops what it created and marks the shop `failed`.
- **Workflow as data:** one rule ("is the target listed for the current state?") rejects skipped, repeated,
  out-of-order and after-final moves. `OrderWorkflow` locks the order row, re-checks the move on it and writes
  history + stock in the same transaction, so a rejected or failing move changes nothing; every move is logged.
- **Stock ledger:** stock lives only on variants; `StockLedger` is the only writer (ledger row per change, all
  lines or none, never clamped, idempotent via `stock_held`). `stock:audit` reconciles stock with the ledger.
- **API:** money is integer cents; key and order commit in one transaction, a failed request stores no key.
- **Expiring holds:** unpaid card orders older than `shop.card_hold_minutes` (30) fail and release stock;
  a payment that lands meanwhile wins, because `paid → failed` is not in the table.

## Problems found & fixed during review

| Symptom | Impact | Fix (each with a regression test, red first) |
|---|---|---|
| Reopening a cancelled order reserved with `max(0, stock - qty)` | silent oversell | reserve is always strict; reopen throws, order stays cancelled |
| Status update and stock sync ran separately, unlocked, on the caller's model | status changed although reservation failed | one transaction, order row locked, move re-checked on the locked row |
| Two provisioning runs could start for one shop | double create/migrate, flapping status | atomic conditional claim + `ShouldBeUnique` |
| Prices and totals as floats/decimals | rounding errors in totals | integer `*_cents` columns end to end |
| Order line without a variant for a product with variants | stock bypassed | lines must name a variant (422 otherwise) |
| Two orders racing for the last unit deadlocked on MySQL (CI race test, invisible on SQLite) | a 500 instead of "out of stock" | `OrderPlacement` locks the variants first, in id order, before inserting lines |
| `composer audit`: Laravel 11 is end of life with open advisories (CRLF in the `email` rule used for `customer_email`) | known vulnerabilities shipped | upgraded to Laravel 12; the audit job now fails the build |

## Quality assurance

| CI job | What it checks |
|---|---|
| `tests (PHP 8.3 / 8.4)` | Pint; PHPUnit Unit, Feature and **Architecture** on SQLite (only `StockLedger` writes `stock`, only `OrderWorkflow` writes states, thin controllers, `strict_types`, tenant connection) |
| `concurrency (MySQL 8)` | two real PHP processes reserve the last unit at the same instant: exactly one wins, audit clean (`--fail-on-skipped`) |
| `static analysis` | Larastan / PHPStan **level 10** on `app/`, `database/`, `routes/`, no baseline |
| `coverage` | pcov line coverage of `app/`, per directory in the job summary; fails below **91 %** (measured 94.3 %) |
| `composer audit` | fails on any known advisory in `composer.lock`; Dependabot proposes updates weekly |

## Known limitations

- A shop stuck in `provisioning` after a worker crash is not reclaimed automatically.
- Architecture rules are text patterns: a tripwire for accidental violations, not a proof.
- Idempotency keys are never pruned. No auth and no payment provider. Next steps: reclaim stale claims,
  per-tenant MySQL users, key pruning, an outbox for state-change events.
- On SQLite `lockForUpdate()` is a no-op; real row locking is exercised only by the MySQL CI job (so the MySQL
  branches of `TenantDatabase` do not count towards coverage). Tests themselves are not analysed by PHPStan.

## How I work with AI

I use Claude Code as a coding agent. `AGENTS.md` (referenced from `CLAUDE.md`) holds the project map, commands
and invariants; non-trivial changes start in plan mode, I review every diff, run the tests myself and keep
commits small. Review caught real agent mistakes here — the silent stock clamp on reopen, the non-atomic status
change, the double-provisioning race and float money (table above). That is why the invariants are now also
**architecture tests**, static analysis and CI jobs: neither an agent nor I can break them without CI going red.
Contributions: see [CONTRIBUTING.md](CONTRIBUTING.md). License: [MIT](LICENSE).
