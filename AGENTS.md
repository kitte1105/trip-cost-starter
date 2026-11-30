# AGENTS.md

## What this repo is
- Take-home exercise: framework-free PHP 8.2 + SQLite (`pdo_sqlite`) + jQuery. No Composer, no build step, no test suite, no CI, no linter.
- Domain: one truck carries consolidated cargo for several clients; each trip's cost is split among those clients and invoiced monthly.
- UI and all user-facing strings are Russian. PHP comments and PHPDoc are Russian, including new code.
- `data/app.sqlite` is gitignored and is the only runtime state. This checkout has no `.git`, so `git diff`/history are unavailable.

## The task (business change)

- Split each trip's cost between the clients present in that trip by cargo volume: `SUM(cargo.volume_m3)` after grouping `cargo` rows by `client_id`. The sum of all client amounts for a trip must equal the trip cost to the kopeck. The result must be deterministic: the same input always produces the same amounts.
- Choose the allocation method for the whole trip, not per cargo row:
  1. if **every** cargo row in the trip has `volume_m3 IS NOT NULL AND > 0`, split by volume;
  2. otherwise, if **every** cargo row has `weight_kg IS NOT NULL AND > 0`, split by weight;
  3. otherwise, split equally between the distinct clients in the trip, not between `cargo` rows.
- `NULL` and `0` are invalid for both volume and weight. An invalid weight alone does not block a volume-based split, but one invalid volume in the trip disables the volume method for the whole trip.
- The new calculation uses integer kopecks and distributes the rounding remainder deterministically. The legacy `calc_share()` remains unchanged in business behavior; do not use it as the new calculation entry point.
- New APIs: `GET /api/trip_split.php?trip_id=...`, `GET /api/billing_preview.php?period=...`, `POST /api/billing_apply.php`. Preview must not write to the database. Apply creates missing calculations, recalculates existing ones, never creates duplicates, and reports what changed.
- New screen `public/billing.php`: month picker, "Show" button, a before/after/difference table per client with totals, and an "Apply" button with confirmation. The "Cost distribution" block on the trip card must read from `trip_split.php` via jQuery, like the other API-driven tables.
- Recalculate October 2026 through the new screen. Keep the old invoices and invoice lines in `invoices` / `invoice_lines`, including sent and exported ones: do not overwrite or delete them. Store the new results in separate tables.
- Clients without trips in the period are not deleted or recalculated: no new calculation rows are created for them, and on the screen "after" equals "before" with difference `0`. If there is no old invoice, "before" is `0.00`.
- Record what the screen showed after applying October in `README.md` as a table. The narrated screen recording is produced by a human; do not claim it exists in the report.

## Where the logic lives

### Database and schema

- `data/app.sqlite` is the only runtime state, recreated from `data/schema.sql` and `data/seed.sql` by `bin/reset-db.php`. Resetting is destructive: only do it when the test data can be discarded.
- `clients` are customers; `trips` hold `cost`, `departure_date`, and `status`. Cancelled trips (`status = 'cancelled'`) are excluded from billing.
- `cargo` holds the goods in a trip. One client can have several cargo rows in the same trip, so aggregate by `client_id` before splitting the cost. `volume_m3` may be `NULL`; `weight_kg` is `NOT NULL` but may be `0`.
- `invoices` / `invoice_lines` are the **old** calculation and the source of the "before" column. New apply must not touch them; `public/export_1c.php` keeps reading only these tables and its format must not change.
- Add separate tables to `data/schema.sql` for new results, for example:
  - `billing_recalculations(id, client_id, period, total_kopecks, created_at)` with a unique key on `(client_id, period)`;
  - `billing_recalculation_lines(id, recalculation_id, trip_id, amount_kopecks, basis)` with a unique key on `(recalculation_id, trip_id)`.
  - `basis` stores the chosen method: `volume`, `weight`, or `equal`. Store amounts as integer kopecks to avoid accumulated floating-point error.
  - Keep the seeded October invoices in `data/seed.sql`; do not seed new calculation rows, so the screen starts with real "before" data.

### Existing code

- `lib/bootstrap.php` loads `db.php`, `functions.php`, and `billing.php`, sets the timezone, and enables error display.
- `lib/db.php` returns the single PDO connection to `data/app.sqlite`, enables exceptions, and turns foreign keys on.
- `lib/functions.php` provides `h()`, `money()`, `num()`, `json_out()`, and the page shell/menu helpers `page_header()` / `page_footer()`. Reuse these in new pages and APIs; keep all user-facing strings in Russian.
- `lib/billing.php` is the main place for calculation logic:
  - `get_trip()` and `get_cargo_by_trip()` fetch a trip and cargo aggregated by client;
  - `choose_split_method($trip_id, $default)` queries which methods are valid for every cargo row; `NULL` and values `<= 0` invalidate a method. It uses the requested available method, otherwise the priority `volume`, `weight`, `equal`;
  - `normalize_cost_divided_by_clients($cost, $client_units)` returns per-client shares and amounts, with the rounding remainder allocated deterministically by `client_id`;
  - `calc_trip_split($trip_id, $split_by = 'volume')` is the new calculation entry point. `calc_share($trip_id)` remains the legacy weight-based calculation used by existing consumers, including `public/load_report.php`;
  - `billing_run_period($period)` currently writes straight to `invoices` / `invoice_lines`; new apply must not reuse it for writes to the old tables.
- `public/trip.php` still renders the share table server-side. Keep the trip and cargo cards there, but move the "Cost distribution" block to jQuery + `trip_split.php`.
- `public/api/trips.php` is the API pattern: prepared statements, filters, and `json_out()`. Follow it for the new endpoints, with validation for `trip_id` and `period` (`YYYY-MM`).
- `public/invoices.php` and `public/billing_run.php` are the old screen and the old immediate-run button. Keep them, but the new `public/billing.php` works with preview/apply and the new tables.
- `public/invoice.php` reads an old invoice from `invoices` / `invoice_lines`. `export_1c.php` reads only sent, not-yet-exported old invoices and must not include the new tables.
- `public/load_report.php` also calls `calc_share()`. After changing the calculation, explicitly preserve the weight-based semantics of the "truck load by weight" report; otherwise its percentages become volume shares.
- `public/js/app.js` provides `esc()`, `money()`, and `num()`; `public/js/trips.js` shows how to load a table with `$.getJSON`. Add `public/js/billing.js` for the new screen.
- The menu lives in `lib/functions.php`: add a link to `billing.php`. Do not confuse the new page `public/billing.php` with the library `lib/billing.php`.

## Commands
```bash
php bin/reset-db.php                 # recreate data/app.sqlite from data/schema.sql + data/seed.sql
php -S localhost:8000 -t public      # pages at /, API at /api/trips.php
php -l path/to/file.php              # the only automated check; run it on every touched PHP file
```
- Verify behavior against the seeded DB, e.g. `curl -s 'http://localhost:8000/api/trips.php?month=2026-10' | jq .`.
- `README.md` has a Docker one-liner; target PHP 8.2 syntax regardless of the image version.

## Conventions
- PHP 8.2: `declare(strict_types=1)` in new or substantially changed files, typed params/returns, `match`, short arrays. Nothing in the tree declares `strict_types` yet.
- Formatting follows PSR-12 for new code: 4 spaces, `[]` arrays, braces on their own line for functions and control structures, 80-char soft / 120-char hard line limits. For a split argument list, the closing parenthesis and opening brace share a line (`): type {`). Legacy code is not reformatted wholesale.
- PHP variables are `snake_case` (`$trip_id`, `$total_weight`). Do not introduce camelCase variables.
- Legacy code is untyped and uses `array()`. String-interpolated SQL is in `billing.php`, `trip.php`, `invoice.php`, `load_report.php`, `export_1c.php`. Prepared statements already exist in `public/api/trips.php` and the invoice list in `invoices.php`. Do not mass-refactor; switch a query to prepared statements when you touch that path.
- No new dependencies or frameworks. Composer + PHPUnit only after the feature works, and only for allocation math.

## Deliverables (assignment)
- `README.md`: implemented behavior, assumptions, limitations, what is not done.
- `docs/ai-session.md`: key prompts and decisions. Does not exist yet.
- The screen recording with spoken commentary is human-produced; never claim it exists.
- Final report: changes, checks run, assumptions, remaining work, and paths to README and AI-session evidence.
