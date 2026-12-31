# One Health AI Lab Calculator (Laravel)

Laravel port of `bdazzilmarketing/onehealthai` (branch `migration/portable`).
The goal is the same application: same screens, same data rules, same
behaviour. The database is MariaDB 10.11 (MySQL 8.0 also works); the
PostgreSQL row-level security of the original is enforced with database
roles, views and stored procedures instead
([docs/security/mysql-access-control.md](docs/security/mysql-access-control.md)).

## Status

| Part | State |
| --- | --- |
| MariaDB/MySQL schema, roles, grants, staff views for the 44 RLS policies, stored procedures (`database/mysql/migrations`) | Done; the original PostgreSQL files are kept for reference in `database/postgres-original` |
| Migration runner (`php artisan onehealth:migrate`) | Done |
| Per-transaction user/service context (`App\Database\Db`) | Done |
| Staff login, two-step sign-in, sessions, role guards (`App\Auth`, `/api/auth/*`) | Done |
| Calculator: public catalog, pricing engine, lead sessions, submissions (`/api/fn/getCalculatorCatalog`, `/api/fn/calculateEstimate`) | Done |
| Admin panel: dashboard, Excel import, dataset versions and publishing, settings, AI prompt versions, audit log, submissions, sales recipients, AI limits (`/api/fn/*`) | Done |
| Private file storage (local or S3-compatible), signed report links | Done |
| AI assistant: chat, cards, scope guard, usage limits, handoff to the calculator (`/api/fn/sendAiMessage`, `getAiPicker`, `sendAiChoice`, `resetAiSession`, `finalizeAiSelection`, `getAiAvailability`) | Done |
| Internal sales report (PDF), sales notification, account emails, delivery ledger (`App\Reports`, `App\Mail`) | Done |
| Scheduled jobs, health checks, report download (`/api/cron/*`, `/api/health`, `/api/files/report/{id}`) | Done |
| Web pages: the original React screens, served by Laravel (`frontend/`, `App\Http\Controllers\WebController`) | Done |
| Browser security headers, same-origin rule for `/api/fn/*` | Done |

Deployment: [docs/deploy-vps.md](docs/deploy-vps.md) (single Ubuntu 24.04 server, including database security settings).

## Database

The application connects as a runtime login that holds three roles but has
none active by default, so on its own it can do nothing. It reaches data only
through `App\Database\Db`, one transaction at a time:

- `withUserContext($userId, $fn)`: `SET ROLE <prefix>_authenticated` and
  `app_set_user($userId)`. Signed-in staff read and write only through the
  `staff_read_<table>` and `staff_write_<table>` views, which admit the rows
  the original row-level security policies admitted.
- `withServiceContext($fn)`: `SET ROLE <prefix>_service` for trusted server work.
- `withAuthContext($fn)`: `SET ROLE <prefix>_auth` for the sign-in tables.

Every helper ends with `SET ROLE NONE`. Do not use Eloquent or the `DB` facade
for application data: a query outside these helpers is refused by the
database. Database functions are called with `$tx->call('procedure', [...])`.

```sh
# 1. Roles and runtime login, once per environment, as the database administrator
php artisan onehealth:db-provision --owner=<migration login> --database=<db>   # prints the SQL
# 2. Schema (migration login)
MIGRATION_DATABASE_URL=mysql://<migration login>:...@127.0.0.1:3306/<db> php artisan onehealth:migrate
```

Never edit an applied file in `database/mysql/migrations`; add a new one.
Schema changes are not transactional in MariaDB: back up before migrating.

SQL conventions for MariaDB and MySQL 8 alike (see `App\Database\Tx`):
no `RETURNING` (generate the id with `Crypto::uuid()` and read the row back),
`ON DUPLICATE KEY UPDATE` instead of `ON CONFLICT`, `in (?)` with a PHP list
instead of `= any(?)`, backticks around the column `key`, `now(6)` for
timestamps, and `?::jsonb` on JSON parameters so they are stored as
PostgreSQL's `jsonb` stored them.

## Staff authentication

`/api/auth/*` answers the same endpoints, cookies and JSON as the original
application, and reads and writes the same `auth` tables in the same formats
(session tokens, link tokens, encrypted authenticator secrets, backup codes,
rate limits). Only the endpoints the admin portal uses are reachable.

- Sessions are checked against the database on every request; routes use the
  `staff` middleware (or `staff:session` for the two-step setup screen) and
  read `$request->attributes->get('staff')` for the user and a database scope
  bound to that user.
- New and changed passwords are stored as Argon2id. A hash stored by the
  original application (scrypt) is still accepted and is replaced with
  Argon2id at that user's next sign-in.
- The caller's address (rate limiting, session records) comes only from the
  trusted resolver configured by `TRUSTED_PROXY_MODE`.
- Calculator submissions (`calculateEstimate`) are limited per caller to 5 a
  minute and 20 an hour (`App\Http\Support\EstimateRateLimit`, counted in the
  cache). Callers without a verified address share one bucket of 20 a minute
  and 100 an hour, so set `TRUSTED_PROXY_MODE` to match the ingress.

## Calculator

`App\Calculator\CalculationEngine` is the single calculation implementation
(`equal_distribution_v1`). Prices are read server-side from the published
dataset and never appear in a response; the browser receives only the public
range. Arithmetic, rounding, number formatting and the stored JSON follow the
original exactly (`App\Support\Js`): `tests/Fixtures/calculator-parity.json`
holds results recorded from the original TypeScript code, and
`tests/Unit/CalculatorParityTest.php` requires the same bytes.

Each original server function `name` is served at `/api/fn/name` and answers
the same JSON. An error the original threw to the browser is answered as
`500 {"message": ...}`.

## Admin panel

`App\Http\Controllers\AdminController` serves the original admin server functions, one endpoint each, at `/api/fn/<name>` (GET for reads without input, POST with the input as the JSON body). Every endpoint sits behind the `staff` guard, checks the caller's role first (`App\Auth\Roles`), and then reads or writes in the caller's own database context, through the staff views, so the database decides again. Answers are the same JSON as before: numeric columns as numbers, timestamps as `2026-01-31T09:30:00.123+00:00`, JSON columns as objects (`Tx::rows`).

**Excel import.** `App\Import\XlsxReader` reads `.xlsx` files (sheets, shared strings, used range, cell values) with the same rules as the spreadsheet library of the original app, and `App\Import\WorkbookParser` is the port of its parser and validation engine. `tests/Fixtures/workbook-parser-parity.json` holds the output of the original parser for the workbooks in `tests/Fixtures/workbooks`; the PHP parser must produce the same bytes. Old-format `.xls` files are not accepted (decided 2026-11-19): they are stored as a failed version with the message "The workbook could not be read".

**File storage.** Uploaded workbooks (and later the internal report PDFs) go to private storage, never a public folder:

| Variable | Meaning |
| --- | --- |
| `FILE_STORE_DRIVER` | `local` or `s3`. Unset: uploads fail closed |
| `FILE_STORE_PATH` | `local`: directory outside the web root that survives deploys |
| `FILE_STORE_S3_ENDPOINT`, `FILE_STORE_S3_BUCKET`, `FILE_STORE_S3_REGION`, `FILE_STORE_S3_ACCESS_KEY_ID`, `FILE_STORE_S3_SECRET_ACCESS_KEY` | `s3`: any S3-compatible service, path-style, Signature Version 4 |

`MAKE_WEBHOOK_URL` and `MAKE_WEBHOOK_SECRET` are only used by the manual "resend to Make" action.

## AI assistant

`App\Ai` is a line-for-line port of the original assistant. A typed message passes, in this order:
input limits, the built-in scope rules, one quota reservation in the database
(`ai_reserve_quota`), a classifier call, the main call, validation of the structured answer
against the published catalog, a final check of the assembled reply and an independent
reviewer call. Any failure answers with a fixed safe message and nothing is saved. Card
clicks never call OpenAI. The assistant is never given a price and cannot return one.

| Variable | Meaning |
| --- | --- |
| `OPENAI_API_KEY` | Unset: the assistant reports itself unavailable and Manual Mode keeps working |
| `AI_QUOTA_HASH_SECRET` | At least 32 characters. Hashes visitor and network identifiers for the limits. Unset: the assistant fails closed |
| `AI_QA_DIAGNOSTICS_TOKEN`, `AI_QA_DIAGNOSTICS_EXPIRES_AT` | Optional content-free diagnostics for QA runs (ISO 8601 expiry, at most 72 hours ahead) |

The model and the system prompt come from the active prompt version in the admin panel.
The texts in `app/Ai/Data/generated.php` (rules, instructions, fixed replies) are copied
mechanically from the original and are not edited by hand.

`tests/Unit/AiParityTest.php` replays about 48,000 recorded checks from the original code
(messages, model answers, card walks, provider payloads) and requires identical results.

## Reports and email

A new submission is stored with its report and notification marked pending. After the
response has been sent, the internal PDF is built from the stored snapshot, saved to private
storage and announced to the active sales recipients. Each step is claimed in the database,
so repeated or concurrent triggers never produce a second report or a second normal
notification; anything that fails is retried by the recovery job (up to five automatic
attempts, backing off 5, 10, 20 and 40 minutes).

The PDF is drawn by `App\Reports\SalesReportPdf` with the standard Helvetica metrics and
lays out every line where the original did. The email templates produce the same HTML and
text. `tests/Unit/ReportParityTest.php` checks both against output recorded from the original.

| Variable | Meaning |
| --- | --- |
| `EMAIL_DRIVER` | `smtp` or `graph`. `log` is for development and refused in production. Unset: sending fails closed |
| `EMAIL_FROM` | Sender shown to recipients |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_SECURE` | `smtp`: STARTTLS is required unless `SMTP_SECURE=true` (implicit TLS, port 465) |
| `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_CLIENT_SECRET`, `GRAPH_SENDER` | `graph`: Microsoft Graph with the Mail.Send application permission |
| `EMAIL_ALLOWED_RECIPIENTS` | Staging: only these addresses or `@domain` entries can receive mail |
| `CONTACT_FORM_RECIPIENT` | Who receives the home page "Get in touch" requests (Reply-To is the visitor; limited to 3 a minute and 10 an hour per caller). Unset: the form answers that it is not available |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | Cloudflare Turnstile (client finding 8) on the calculator, the "Get in touch" form, the AI chat (message, card choice, handoff) and staff sign-in, password links, password change and two-step sign-in and setup. Both empty: off. Either set: on, and a request without a valid check is refused (403 `TURNSTILE_REQUIRED`). Each passed check issues a 30-minute signed HttpOnly cookie bound to the caller's address, which the AI chat and the two-step and password-change steps accept instead of a new check; the calculator, contact form, sign-in and password links always need a fresh one. The browser and the server must reach `https://challenges.cloudflare.com`; the security headers then allow it for scripts and frames |
| `TURNSTILE_HOSTNAMES` | Optional, comma-separated hostnames a token may come from. Default: the host of `PUBLIC_SITE_URL` |

## Scheduled jobs and health checks

The jobs are HTTP endpoints, so the server's crontab only needs `curl`. Without a
`CRON_SECRET` of at least 32 characters every call answers 404.

```cron
*/5 * * * * curl -fsS -H "Authorization: Bearer $CRON_SECRET" https://<host>/api/cron/sales-report-recovery
7 * * * *   curl -fsS -H "Authorization: Bearer $CRON_SECRET" https://<host>/api/cron/maintenance
```

`maintenance` clears finished AI usage windows, expired sessions and links, and email
ledger rows older than 30 days. `/api/health` answers when the process is up and
`/api/health/ready` when the database answers; neither gives any detail.

## Web pages

`frontend/` holds the screens of the original application, unchanged: the same routes,
components, styles and package versions (`bun.lock`). Three things differ from the original
front end, because there is no Node server behind it any more:

- `src/lib/*.functions.ts` call the Laravel endpoints under `/api/fn/` with `fetch`
  (`src/lib/server-fn.ts`) instead of TanStack server functions. Their answers are not typed.
- The pages are built as a single-page app. Laravel answers every page address with the same
  prerendered shell (`resources/web/shell.html`) and the browser renders the page. Addresses
  that are not a page answer 404 with the shell, which shows "Page not found".
- `src/routes/app-shell.tsx` is the build-only address the shell is prerendered at.

The sign-in pages still use the same browser client against `/api/auth/*`.

```sh
cd frontend
bun install --frozen-lockfile
bun run build      # builds, then copies to public/assets and resources/web/shell.html
bun run dev        # development server on :8080, /api proxied to `php artisan serve`
```

The built files are committed, so the server needs neither Node nor Bun. After changing
anything in `frontend/`, run the build and commit the result with it.

Every response carries the original security headers (`App\Http\Middleware\SecurityHeaders`).
The `/api/fn/*` endpoints refuse cross-site calls the way the original server functions did
(`App\Http\Middleware\SameOriginOnly`): `Sec-Fetch-Site` must be `same-origin`, or else the
`Origin` or `Referer` must be this site. Laravel's own session, cookies and CSRF token are not used.

## Tests

```sh
php vendor/bin/phpunit
```

The database tests need a MariaDB 10.11+ or MySQL 8.0+ server and an
administrator login: `ONEHEALTH_TEST_DB_URL`, default
`mysql://root:root@127.0.0.1:3309`, for example
`docker run -d -p 127.0.0.1:3309:3306 -e MARIADB_ROOT_PASSWORD=root mariadb:10.11`.
Each test class creates its own database, roles and logins and removes them
afterwards. `tests/Database/SecurityPolicyTest.php` has one test per original
row-level security policy.
