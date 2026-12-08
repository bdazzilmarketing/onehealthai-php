# Deploying to Cloudways

The application is a standard Laravel app: PHP 8.3, Apache/Nginx with the web
root at `public/`, and the server's own MariaDB database (Cloudways' default,
10.11 on our server; MySQL 8.0 also works). Nothing has to be built on the
server: the web pages are committed already built (`public/assets`,
`resources/web/shell.html`).

Steps marked **check** have not been tried on a Cloudways server yet.

## 1. Database (MariaDB on the Cloudways server)

The database rules that PostgreSQL enforced with row-level security are now
enforced with separate database roles, views and stored procedures
(`docs/security/mysql-access-control.md`). That needs two logins and three
roles instead of the single database user Cloudways creates for an
application:

| Login or role | Used by | Privileges |
| --- | --- | --- |
| Migration login (for example the Cloudways application user) | `php artisan onehealth:migrate` only | All privileges on the application database **with grant option** |
| `onehealth_app` (runtime login) | The web application (`DATABASE_URL`) | Holds the three roles below, none active by default |
| `onehealth_service`, `onehealth_authenticated`, `onehealth_auth` (roles) | Switched on per transaction by the application | Granted by the migrations |

Roles and logins are server-wide, and a Cloudways application user cannot
create them. **Check**: ask Cloudways support (live chat or ticket) to run a
short SQL script as the database administrator once:

1. On the server, print the script (replace the names with yours):

   ```sh
   php artisan onehealth:db-provision --owner=<cloudways db user> --owner-host=localhost --database=<cloudways db name>
   ```

   It is the same as `database/mysql/scripts/provision-mariadb.example.sql`
   with your names. Replace `CHANGE_ME_APP_PASSWORD` with a new strong
   password (`openssl rand -base64 32`) before sending it, or ask support to
   set the password and tell you over a private channel. **Check** the host
   part of the logins: Cloudways lists application users as `@'localhost'`
   or `@'%'` (*Application → Access Details* shows the user; support can
   confirm). Use the same host for `DB_APP_LOGIN_HOST`.
2. After support confirms, apply the schema as the migration login:

   ```sh
   MIGRATION_DATABASE_URL='mysql://<cloudways db user>:<password>@127.0.0.1:3306/<cloudways db name>' php artisan onehealth:migrate
   ```

   This creates the tables, views and procedures and grants the roles their
   privileges. Take a database backup first whenever you run it on a
   database that holds data: MariaDB cannot roll back a half-applied schema
   change.
3. The web application's `DATABASE_URL` uses `onehealth_app`, never the
   migration login. Keep `MIGRATION_DATABASE_URL` out of the server's `.env`.

If several environments share one server (for example staging and
production), give each its own `DB_ROLE_PREFIX` and runtime login name.

## 2. Cloudways application

1. Create a **Laravel** application. In *Server → Settings & Packages* choose
   PHP 8.3. `php -m` must list `pdo_mysql` (standard on Cloudways).
2. *Application → Deployment via Git*: add the deploy key to the GitHub
   repository, branch `main`, deployment path empty (the repository root goes
   to `public_html`). The Laravel web root `public_html/public` is the default.
3. Over SSH in `public_html`:

   ```sh
   composer install --no-dev --optimize-autoloader
   cp .env.example .env    # then fill it in (next section)
   php artisan key:generate
   php artisan config:cache && php artisan route:cache
   ```

   Run the last line again after every deploy or `.env` change.
4. *Application → Application Settings*: turn **Varnish off** for this
   application. Pages and API answers depend on cookies and must not be cached.
5. *Server → Settings & Packages → Basic*: set the execution limit to at
   least 120 seconds. One AI turn can take close to a minute.
6. Enable the free SSL certificate and force HTTPS. Session cookies are
   `Secure` and only work over HTTPS.

## 3. Settings (`.env`)

`.env.example` lists every setting with a comment. The ones that must be set:

| Setting | Value |
| --- | --- |
| `APP_URL`, `PUBLIC_SITE_URL`, `ADMIN_SITE_URL` | The site address, for example `https://onehealthai.bdazzil.dev` |
| `DATABASE_URL` | `mysql://onehealth_app:<password>@127.0.0.1:3306/<cloudways db name>` |
| `DB_CONNECTION`, `DB_ROLE_PREFIX`, `DB_APP_LOGIN_HOST` | `mariadb`, `onehealth` (or the prefix used in step 1), and the login's host (`%` or `localhost`) |
| `AUTH_SECRET` | 32+ random characters. Changing it later signs everyone out |
| `AI_QUOTA_HASH_SECRET` | 32+ random characters |
| `CRON_SECRET` | 32+ random characters |
| `FILE_STORE_DRIVER=local`, `FILE_STORE_PATH` | A folder outside `public_html` that deploys do not touch, for example `/home/master/applications/<app>/private_html/onehealth-files` |
| `EMAIL_DRIVER` and its `SMTP_*` or `GRAPH_*` values | See the README. On staging also set `EMAIL_ALLOWED_RECIPIENTS` |
| `OPENAI_API_KEY` | Without it the assistant reports itself unavailable; Manual Mode works |
| `TRUSTED_PROXY_MODE` | Start with `none` (all visitors share one rate limit). **Check** which address PHP sees behind Cloudways' Nginx before switching to `header` with `CLIENT_IP_HEADER=x-forwarded-for` and `TRUSTED_PROXY_CIDRS=127.0.0.1/32` |

Generate secrets on the server with `openssl rand -base64 48`.

## 4. Scheduled jobs

*Application → Cron Job Management*, two jobs of type `curl`:

```cron
*/5 * * * * curl -fsS -m 120 -H "Authorization: Bearer <CRON_SECRET>" https://<site>/api/cron/sales-report-recovery >/dev/null
7 * * * *   curl -fsS -m 120 -H "Authorization: Bearer <CRON_SECRET>" https://<site>/api/cron/maintenance >/dev/null
```

## 5. First account

```sh
php artisan onehealth:bootstrap-super-admin you@example.com --create
```

prints a single-use activation link (valid 72 hours). Opening it sets the
password; the portal then asks for two-step sign-in set-up. The command
refuses once a Super Admin can sign in. Further accounts are created in
*User Management*. Datasets are loaded by uploading the Excel workbooks in
*Data Management*.

## 6. Checks after a deploy

- `https://<site>/api/health/ready` answers `{"status":"ready"}`.
- The home page, `/calculator` and `/adminpanel` load.
- *Admin Portal → Integrations* shows the configured services.
- Both cron URLs answer `{"ok":true,...}` with the secret and 404 without it.

## Updating

Pull the new commit (*Deployment via Git → Pull*), then over SSH:

```sh
composer install --no-dev --optimize-autoloader
MIGRATION_DATABASE_URL=... php artisan onehealth:migrate   # only when database/mysql/migrations changed; back up first
php artisan config:cache && php artisan route:cache
```
