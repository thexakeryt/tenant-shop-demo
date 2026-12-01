# Contributing

This is a small demo project; issues and focused pull requests are welcome.

**Humans**

1. Fork, branch from `main`, keep one concern per commit with a clear message.
2. Before pushing, run what CI runs:
   ```bash
   vendor/bin/pint --test && vendor/bin/phpstan analyse && php artisan test && composer audit
   ```
3. Every behaviour change ships with a test (unit for pure domain logic, feature for DB/HTTP). Never weaken or
   delete a test to make a change pass; if an invariant really must change, change rule, test and docs together.
4. Open a pull request. All jobs of the `tests` workflow must be green: PHP 8.3/8.4 tests, static analysis
   (PHPStan level 10), coverage (threshold in `.github/workflows/tests.yml`), `composer audit` and the MySQL
   concurrency race.

**AI coding agents** read [AGENTS.md](AGENTS.md) first: project map, commands and the invariants the
architecture tests enforce.
