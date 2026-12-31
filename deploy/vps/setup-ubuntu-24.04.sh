#!/usr/bin/env bash
# One Health AI Lab Calculator: single-server install on Ubuntu 24.04 LTS
# (nginx, PHP 8.3, MariaDB 10.11), run as root.
#
#   setup-ubuntu-24.04.sh base           packages, firewall, users, database roles; prints the deploy key
#   setup-ubuntu-24.04.sh app [domain]   code (git clone, or a release package unpacked in
#                                        /srv/onehealth/app), .env, migrations, nginx, HTTPS, cron, backups
#   setup-ubuntu-24.04.sh update         pull (or a newly unpacked release), PHP libraries, migrations
#                                        (after a backup), caches
#
# The domain defaults to <ip-with-dashes>.sslip.io, which resolves to the server
# without any DNS change. Secrets are generated here and only stored in
# /srv/onehealth/app/.env and /root/onehealth-db.cnf (both readable by their owner only).
#
# Database security (client conditions, 2026-12-08): own schema `onehealth`;
# non-human logins only (onehealth_owner for migrations, onehealth_app at run
# time, both REQUIRE SSL); no global privileges; MariaDB on 127.0.0.1 only and
# closed in the firewall; TLS required on every TCP connection; InnoDB, logs and
# temporary files encrypted at rest with AES-256.
set -euo pipefail

APP_USER=onehealth
APP_HOME=/srv/onehealth
APP_DIR=$APP_HOME/app
FILES_DIR=$APP_HOME/files
REPO=git@github.com:bdazzilmarketing/onehealthai-php.git
# Branch to install and update from (a test server can pin a pull request branch).
BRANCH=${ONEHEALTH_BRANCH:-main}
DB_NAME=onehealth
DB_OWNER=onehealth_owner
DB_HOST=127.0.0.1
DB_CA=/etc/mysql/ssl/ca.pem
DB_APP=onehealth_app
ROLE_PREFIX=onehealth
OWNER_CNF=/root/onehealth-db.cnf
PHP=php8.3

log() { printf '\n== %s\n' "$*"; }
secret() { openssl rand -base64 48 | tr -d '\n/+=' | cut -c1-48; }
as_app() { sudo -u "$APP_USER" -H bash -c "cd '$APP_DIR' && $*"; }

# TLS for every TCP connection and InnoDB encryption at rest (AES-256, file key
# management). MariaDB still listens on 127.0.0.1 only.
db_security() {
  local ssl=/etc/mysql/ssl enc=/etc/mysql/encryption
  install -d -o mysql -g mysql -m 750 "$ssl" "$enc"
  if [ ! -f "$ssl/server-cert.pem" ]; then
    openssl req -x509 -newkey rsa:3072 -nodes -days 3650 -subj "/CN=onehealth-mariadb-ca" \
      -keyout "$ssl/ca-key.pem" -out "$ssl/ca.pem" 2>/dev/null
    openssl req -newkey rsa:3072 -nodes -subj "/CN=127.0.0.1" \
      -keyout "$ssl/server-key.pem" -out "$ssl/server.csr" 2>/dev/null
    printf 'subjectAltName=IP:127.0.0.1,DNS:localhost\n' > "$ssl/san.ext"
    openssl x509 -req -in "$ssl/server.csr" -CA "$ssl/ca.pem" -CAkey "$ssl/ca-key.pem" -CAcreateserial \
      -days 3650 -extfile "$ssl/san.ext" -out "$ssl/server-cert.pem" 2>/dev/null
    rm -f "$ssl/server.csr" "$ssl/san.ext"
    chown mysql:mysql "$ssl"/*; chmod 640 "$ssl"/*-key.pem; chmod 644 "$ssl/ca.pem" "$ssl/server-cert.pem"
    chmod 755 "$ssl"
  fi
  if [ ! -f "$enc/keyfile.enc" ]; then
    umask 077
    openssl rand -hex 32 > "$enc/keyfile.key"
    printf '1;%s\n' "$(openssl rand -hex 32)" \
      | openssl enc -aes-256-cbc -md sha1 -pass "file:$enc/keyfile.key" -out "$enc/keyfile.enc"
    chown mysql:mysql "$enc"/*; chmod 400 "$enc"/*
    umask 022
  fi
  cat > /etc/mysql/mariadb.conf.d/90-onehealth-security.cnf <<CNF
[mariadbd]
bind-address = 127.0.0.1
# Match logins by IP: without this, 127.0.0.1 resolves to 'localhost' and the @'127.0.0.1' logins are refused.
skip-name-resolve = ON
# TLS: every TCP connection must be encrypted (the local socket is root-only administration).
ssl_ca = $ssl/ca.pem
ssl_cert = $ssl/server-cert.pem
ssl_key = $ssl/server-key.pem
tls_version = TLSv1.2,TLSv1.3
require_secure_transport = ON
# Encryption at rest: AES-256 keys from the file key management plugin.
plugin_load_add = file_key_management
file_key_management_filename = $enc/keyfile.enc
file_key_management_filekey = FILE:$enc/keyfile.key
file_key_management_encryption_algorithm = AES_CBC
innodb_encrypt_tables = FORCE
innodb_encrypt_log = ON
innodb_encrypt_temporary_tables = ON
innodb_encryption_threads = 4
encrypt_tmp_disk_tables = ON
encrypt_tmp_files = ON
encrypt_binlog = ON
aria_encrypt_tables = ON
CNF
  systemctl restart mariadb
}

base() {
  log "Packages"
  export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a
  # On a fresh server the first-boot unattended upgrade may hold the apt lock.
  local apt=(apt-get -o DPkg::Lock::Timeout=900 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
  "${apt[@]}" update -q
  "${apt[@]}" -y -q upgrade
  "${apt[@]}" install -y -q nginx mariadb-server git unzip curl ca-certificates cron sudo openssl gzip \
    "$PHP"-fpm "$PHP"-cli "$PHP"-mysql "$PHP"-mbstring "$PHP"-xml "$PHP"-curl "$PHP"-zip \
    "$PHP"-intl "$PHP"-bcmath "$PHP"-gmp \
    composer certbot python3-certbot-nginx ufw fail2ban unattended-upgrades
  dpkg-reconfigure -f noninteractive unattended-upgrades

  log "Firewall: SSH, HTTP and HTTPS only (MariaDB listens on localhost only)"
  ufw allow OpenSSH
  ufw allow 'Nginx Full'
  ufw --force enable

  log "MariaDB: TLS required, encryption at rest"
  db_security

  log "Application user"
  id "$APP_USER" >/dev/null 2>&1 || useradd --system --create-home --home-dir "$APP_HOME" --shell /bin/bash "$APP_USER"
  install -d -o "$APP_USER" -g "$APP_USER" -m 750 "$APP_HOME" "$FILES_DIR"
  usermod -aG "$APP_USER" www-data
  install -d -o "$APP_USER" -g "$APP_USER" -m 700 "$APP_HOME/.ssh"
  if [ ! -f "$APP_HOME/.ssh/id_ed25519" ]; then
    sudo -u "$APP_USER" -H ssh-keygen -q -t ed25519 -N '' -C "onehealth-deploy@$(hostname)" -f "$APP_HOME/.ssh/id_ed25519"
  fi
  sudo -u "$APP_USER" -H bash -c 'ssh-keyscan -t ed25519 github.com >> ~/.ssh/known_hosts 2>/dev/null; sort -u -o ~/.ssh/known_hosts ~/.ssh/known_hosts'

  log "Database and migration login"
  mariadb -e "DELETE FROM mysql.global_priv WHERE User=''; DROP DATABASE IF EXISTS test; FLUSH PRIVILEGES;"
  if [ ! -f "$OWNER_CNF" ]; then
    umask 077
    printf '[client]\nuser=%s\npassword=%s\nhost=127.0.0.1\nssl-ca=/etc/mysql/ssl/ca.pem\nssl-verify-server-cert\n' "$DB_OWNER" "$(secret)" > "$OWNER_CNF"
  fi
  local owner_pw; owner_pw=$(sed -n 's/^password=//p' "$OWNER_CNF")
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_OWNER'@'127.0.0.1' IDENTIFIED BY '$owner_pw' REQUIRE SSL;
ALTER USER '$DB_OWNER'@'127.0.0.1' IDENTIFIED BY '$owner_pw' REQUIRE SSL;
SQL

  install -m 750 "$0" /usr/local/sbin/onehealth-setup

  log "Done. Add this read-only deploy key to the GitHub repository, then run: onehealth-setup app"
  cat "$APP_HOME/.ssh/id_ed25519.pub"
}

write_env() {
  local domain=$1 app_pw=$2
  umask 027
  cat > "$APP_DIR/.env" <<ENV
APP_NAME="One Health AI Lab Calculator"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://$domain
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=info
DB_CONNECTION=mariadb
DATABASE_URL=mysql://$DB_APP:$app_pw@$DB_HOST:3306/$DB_NAME
MYSQL_ATTR_SSL_CA=$DB_CA
DB_ROLE_PREFIX=$ROLE_PREFIX
DB_APP_LOGIN_HOST=$DB_HOST
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
AUTH_SECRET=$(secret)
ADMIN_SITE_URL=https://$domain
PUBLIC_SITE_URL=https://$domain
TRUSTED_PROXY_MODE=direct
FILE_STORE_DRIVER=local
FILE_STORE_PATH=$FILES_DIR
EMAIL_DRIVER=smtp
EMAIL_FROM="One Health Estimator <noreply@example.com>"
SMTP_HOST=
SMTP_PORT=587
SMTP_USER=
SMTP_PASSWORD=
# Home page "Get in touch" form: who receives the requests (empty: the form shows "not available").
CONTACT_FORM_RECIPIENT=
# Cloudflare Turnstile keys for the calculator and contact form (both empty: check off).
TURNSTILE_SITE_KEY=
TURNSTILE_SECRET_KEY=
CRON_SECRET=$(openssl rand -hex 32)
OPENAI_API_KEY=
AI_QUOTA_HASH_SECRET=$(secret)
ENV
  chown "$APP_USER:$APP_USER" "$APP_DIR/.env"
  chmod 640 "$APP_DIR/.env"
}

migrate() {
  local owner_pw; owner_pw=$(sed -n 's/^password=//p' "$OWNER_CNF")
  as_app "$PHP artisan config:clear >/dev/null"
  # The migration login is passed for this command only and never written to .env.
  sudo -u "$APP_USER" -H env MIGRATION_DATABASE_URL="mysql://$DB_OWNER:$owner_pw@$DB_HOST:3306/$DB_NAME" \
    bash -c "cd '$APP_DIR' && $PHP artisan onehealth:migrate"
}

# PHP libraries. A release package ships vendor/ ready to run (no outbound
# access needed); a git checkout installs it with composer.
php_deps() {
  if [ -f "$APP_DIR/VERSION" ] && [ -f "$APP_DIR/vendor/autoload.php" ]; then
    log "PHP libraries (bundled vendor/ from the release package)"
    chown -R "$APP_USER:$APP_USER" "$APP_DIR/vendor"
  else
    as_app "composer install --no-dev --optimize-autoloader --no-interaction"
  fi
}

cache() {
  as_app "$PHP artisan config:cache && $PHP artisan route:cache"
}

backup_db() {
  umask 077
  install -d -m 700 /var/backups/onehealth
  mariadb-dump --defaults-extra-file="$OWNER_CNF" --single-transaction --routines --triggers "$DB_NAME" \
    | gzip > "/var/backups/onehealth/$DB_NAME-$(date +%Y%m%d-%H%M%S).sql.gz"
}

app() {
  local ip domain
  ip=$(hostname -I | awk '{print $1}')
  domain=${1:-$(echo "$ip" | tr . -).sslip.io}

  if [ -f "$APP_DIR/artisan" ] && [ ! -d "$APP_DIR/.git" ]; then
    log "Code (release package already unpacked in $APP_DIR)"
    chown -R "$APP_USER:$APP_USER" "$APP_DIR"
  elif [ ! -d "$APP_DIR/.git" ]; then
    log "Code (branch $BRANCH)"
    sudo -u "$APP_USER" -H git clone --branch "$BRANCH" "$REPO" "$APP_DIR"
  fi
  php_deps

  log "Runtime login and roles (DB_ROLE_PREFIX=$ROLE_PREFIX)"
  local app_pw
  if [ -f "$APP_DIR/.env" ]; then
    app_pw=$(sed -n "s#^DATABASE_URL=mysql://$DB_APP:\([^@]*\)@.*#\1#p" "$APP_DIR/.env")
  else
    app_pw=$(secret)
    write_env "$domain" "$app_pw"
    as_app "$PHP artisan key:generate --force"
  fi
  as_app "$PHP artisan onehealth:db-provision --owner=$DB_OWNER --owner-host=$DB_HOST --database=$DB_NAME" \
    | sed "s/CHANGE_ME_APP_PASSWORD/$app_pw/g" | mariadb
  mariadb -e "ALTER USER '$DB_APP'@'$DB_HOST' REQUIRE SSL"

  log "Schema"
  migrate

  log "PHP-FPM pool and limits"
  cat > /etc/php/8.3/fpm/pool.d/onehealth.conf <<POOL
[onehealth]
user = $APP_USER
group = $APP_USER
listen = /run/php/onehealth.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
php_admin_value[max_execution_time] = 120
php_admin_value[memory_limit] = 256M
php_admin_value[post_max_size] = 25M
php_admin_value[upload_max_filesize] = 20M
php_admin_flag[expose_php] = off
POOL
  rm -f /etc/php/8.3/fpm/pool.d/www.conf
  systemctl restart php8.3-fpm

  log "nginx for $domain"
  cat > /etc/nginx/sites-available/onehealth <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $domain;
    root $APP_DIR/public;
    index index.php;
    client_max_body_size 25m;
    server_tokens off;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/onehealth.sock;
        fastcgi_read_timeout 130s;
    }
    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX
  sed -i 's/^\s*#\?\s*server_tokens.*/\tserver_tokens off;/' /etc/nginx/nginx.conf
  ln -sf /etc/nginx/sites-available/onehealth /etc/nginx/sites-enabled/onehealth
  rm -f /etc/nginx/sites-enabled/default
  nginx -t && systemctl reload nginx

  log "HTTPS (Let's Encrypt)"
  certbot --nginx --non-interactive --agree-tos --register-unsafely-without-email --redirect -d "$domain"

  log "Caches"
  cache

  log "Scheduled jobs and nightly database backup"
  cat > /usr/local/bin/onehealth-cron <<CRON
#!/bin/sh
# Calls /api/cron/<job>; the secret is read from .env and never written elsewhere.
SECRET=\$(sed -n 's/^CRON_SECRET=//p' $APP_DIR/.env)
exec curl -fsS -m 120 -H "Authorization: Bearer \$SECRET" "https://$domain/api/cron/\$1"
CRON
  chmod 755 /usr/local/bin/onehealth-cron
  cat > /etc/cron.d/onehealth <<CRONTAB
*/5 * * * * $APP_USER /usr/local/bin/onehealth-cron sales-report-recovery >/dev/null 2>&1
7 * * * *   $APP_USER /usr/local/bin/onehealth-cron maintenance >/dev/null 2>&1
30 2 * * *  root /usr/local/sbin/onehealth-setup backup >/dev/null 2>&1
CRONTAB

  log "Checks"
  curl -fsS "https://$domain/api/health"; echo
  curl -sS "https://$domain/api/health/ready"; echo
  echo "Site: https://$domain"
  echo "First account: sudo -u $APP_USER -H $PHP $APP_DIR/artisan onehealth:bootstrap-super-admin you@example.com --create"
}

update() {
  log "Backup before update"
  backup_db
  if [ -d "$APP_DIR/.git" ]; then
    as_app "git fetch origin '$BRANCH' && git reset --hard 'origin/$BRANCH'"
  else
    # Release package install: the new release was unpacked over $APP_DIR (keeping .env).
    chown -R "$APP_USER:$APP_USER" "$APP_DIR"
  fi
  php_deps
  migrate
  cache
  systemctl reload php8.3-fpm
}

backup() {
  backup_db
  find /var/backups/onehealth -name '*.sql.gz' -mtime +14 -delete
}

[ "$(id -u)" = 0 ] || { echo "Run as root." >&2; exit 1; }
case "${1:-}" in
  base) base ;;
  app) app "${2:-}" ;;
  update) update ;;
  backup) backup ;;
  *) echo "Usage: $0 base | app [domain] | update | backup" >&2; exit 2 ;;
esac
