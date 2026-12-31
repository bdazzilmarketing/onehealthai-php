# Deploying to a single Ubuntu 24.04 server

`deploy/vps/setup-ubuntu-24.04.sh` installs the whole application on one
server: nginx, PHP 8.3, MariaDB 10.11 (all from Ubuntu 24.04), HTTPS from
Let's Encrypt, the scheduled jobs and a nightly database backup. Run it as
root.

```sh
setup-ubuntu-24.04.sh base          # packages, firewall, database security; prints a deploy key
# add the key to the GitHub repository as a read-only deploy key
onehealth-setup app [domain]        # code, .env, roles, schema, nginx, HTTPS, cron
onehealth-setup update              # later deploys: backup, pull main, composer, migrations, caches
# To install or update from another branch (for example a pull request on a test
# server), set ONEHEALTH_BRANCH=<branch> for the app and update commands.
```

### Installing from the release package (no GitHub access)

```sh
apt-get update && apt-get install -y unzip
unzip onehealth-ai-php-<version>.zip -d /tmp/onehealth
bash /tmp/onehealth/deploy/vps/setup-ubuntu-24.04.sh base    # ignore the deploy key it prints
install -d /srv/onehealth/app && cp -a /tmp/onehealth/. /srv/onehealth/app/
onehealth-setup app your.domain.example                      # finds the unpacked code, skips git
```

The release package includes `vendor/` (the PHP libraries, at the versions in
`composer.lock`), so installing it needs no outbound access and the library
code can be reviewed before it runs. `app` and `update` use the bundled
`vendor/` when `VERSION` is present; a git checkout runs `composer install`.

For a later release, remove the old `vendor/` and unpack the new package over
`/srv/onehealth/app` (the `.env` there is kept), then run
`onehealth-setup update`:

```sh
unzip onehealth-ai-php-<version>.zip -d /tmp/onehealth-new
rm -rf /srv/onehealth/app/vendor && cp -a /tmp/onehealth-new/. /srv/onehealth/app/
# Keep the installed helper in step with the release (an older copy runs composer instead).
install -m 750 /srv/onehealth/app/deploy/vps/setup-ubuntu-24.04.sh /usr/local/sbin/onehealth-setup
onehealth-setup update
```

Without a domain the site is served at `<ip-with-dashes>.sslip.io`, which
resolves to the server without a DNS change. For a real domain, point its A
record at the server first and pass it to `app`.

Secrets are generated on the server and stored only in
`/srv/onehealth/app/.env` (the application user) and `/root/onehealth-db.cnf`
(the migration login). Nobody needs to see them. Fill in the email and OpenAI
settings in `.env` afterwards, and `CONTACT_FORM_RECIPIENT` (the address that
receives the home page "Get in touch" requests; add the line if an older
`.env` lacks it) and the Cloudflare Turnstile keys `TURNSTILE_SITE_KEY` and
`TURNSTILE_SECRET_KEY` (the bot check on the calculator and contact form; it
stays off while both are empty, and needs outbound HTTPS to
`challenges.cloudflare.com`), then run
`sudo -u onehealth php8.3 /srv/onehealth/app/artisan config:cache`.

First account:

```sh
sudo -u onehealth -H php8.3 /srv/onehealth/app/artisan onehealth:bootstrap-super-admin you@example.com --create
```

## Database security

These are the conditions the client's DevOps and cyber security teams set on
2026-12-08, and how this set-up meets them. The same settings apply to any
other MariaDB or MySQL server that hosts the application.

| Condition | How it is met |
| --- | --- |
| A dedicated schema | Database `onehealth`, used by nothing else |
| A dedicated non-human service account | `onehealth_app` (runtime) and `onehealth_owner` (migrations only). Neither is a person's login |
| Only the required operations, no DROP, CREATE USER or global privileges | `onehealth_app` holds only `USAGE` globally. Its three roles have `SELECT`, `INSERT`, `UPDATE` and `DELETE` on specific tables and views of `onehealth`, and `EXECUTE` on its procedures, nothing else. `DELETE` is needed by a few admin actions (for example removing a report recipient). The roles are switched on per transaction (`docs/security/mysql-access-control.md`). DDL is done only by `onehealth_owner` during a deploy |
| Network access only from the application | MariaDB listens on `127.0.0.1` only, and the firewall allows SSH, HTTP and HTTPS only. Both logins are defined for host `127.0.0.1`. In a cluster, use the database host's network policy to allow only the application's namespace or workload |
| Not exposed to the browser, internet or public users | As above. The browser only talks to the PHP backend |
| SQL injection protection, parameterised queries | All queries use PDO prepared statements with real server-side preparation (`ATTR_EMULATE_PREPARES=false`) |
| TLS between the backend and the database | `require_secure_transport=ON` and both logins are `REQUIRE SSL`. The application verifies the server certificate against `MYSQL_ATTR_SSL_CA`. A connection with the wrong CA is refused, which was tested on MariaDB 10.11 |
| Encryption at rest (AES-256) | `file_key_management` with a 256-bit key: `innodb_encrypt_tables=FORCE` (no table can be created unencrypted), plus the redo log, temporary tables and files, the binary log and Aria tables. Tested: all 33 tables report encryption |
| Record-level authorization in the backend APIs | Every server function checks the caller's role (`App\Auth\Roles`). The database enforces it again: staff requests can only reach the `staff_read_*` and `staff_write_*` views, which check the user's roles (`SecurityPolicyTest`, one test per original policy) |

The encryption key file is on the same server, readable only by MariaDB. That
protects disks, snapshots and backups taken away from the server. On a managed
platform, use its key management service instead (for example the
`aws_key_management` or `hashicorp_key_management` plugin) and keep the other
settings.

The nightly backups in `/var/backups/onehealth` are plain SQL dumps, readable
only by root. Keep copies off the server on encrypted storage.

### Settings for another server

```ini
[mariadbd]
bind-address = 127.0.0.1
skip-name-resolve = ON
ssl_ca = /etc/mysql/ssl/ca.pem
ssl_cert = /etc/mysql/ssl/server-cert.pem
ssl_key = /etc/mysql/ssl/server-key.pem
tls_version = TLSv1.2,TLSv1.3
require_secure_transport = ON
plugin_load_add = file_key_management
file_key_management_filename = /etc/mysql/encryption/keyfile.enc
file_key_management_filekey = FILE:/etc/mysql/encryption/keyfile.key
file_key_management_encryption_algorithm = AES_CBC
innodb_encrypt_tables = FORCE
innodb_encrypt_log = ON
innodb_encrypt_temporary_tables = ON
encrypt_tmp_disk_tables = ON
encrypt_tmp_files = ON
encrypt_binlog = ON
aria_encrypt_tables = ON
```

On MySQL 8.0 the equivalents are `require_secure_transport=ON`, a keyring
component, and `default_table_encryption=ON` with
`table_encryption_privilege_check=ON`.

Application `.env`:

```sh
DATABASE_URL=mysql://onehealth_app:<password>@<db host>:3306/onehealth
MYSQL_ATTR_SSL_CA=/path/to/ca.pem
DB_APP_LOGIN_HOST=<host part of the login>
```
