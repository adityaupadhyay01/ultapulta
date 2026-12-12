# Deploying ULTAPULTA

Paths, the database name and the release folder still use the technical name `project-workspace` / `project_workspace` (the project's earlier name). They are identifiers only and were kept so existing installations, cron jobs and backups keep working.

The application has **not been deployed publicly** as part of this project. This guide describes the intended setup; the steps were exercised locally (Apache 2.4 + PHP 8.2 + MariaDB 10.4 on Windows/XAMPP) but not on a production server.

## Recommended stack

| Layer | Choice |
|---|---|
| OS | Ubuntu 22.04/24.04 LTS or Debian 12 |
| PHP | 8.2 or 8.3 (PHP-FPM or mod_php) with `pdo_mysql`, `mbstring`, `fileinfo`, `zip` — **never PHP 7.1/7.2 in public** (end of life) |
| Database | MySQL 8.0 or MariaDB 10.6+/10.11 |
| Web server | Apache 2.4 with `mod_rewrite`, `mod_ssl`, `mod_headers` |
| TLS | Let's Encrypt (certbot) |
| Storage | A persistent volume outside the web root, e.g. `/var/lib/project-workspace/storage/files` |

## Steps

```bash
# 1. Packages
sudo apt install apache2 php8.2 libapache2-mod-php8.2 php8.2-mysql php8.2-mbstring php8.2-zip mariadb-server certbot python3-certbot-apache
sudo a2enmod rewrite ssl headers

# 2. Code (from a release ZIP built with `php bin/build-release.php`, or a git checkout)
sudo mkdir -p /var/www/project-workspace && cd /var/www/project-workspace
composer install --no-dev --optimize-autoloader

# 3. Configuration
sudo cp deploy/.env.production.example .env && sudo chmod 600 .env
#    edit APP_URL, DB_*, STORAGE_PATH, LOG_PATH
sudo cp deploy/php-production.ini /etc/php/8.2/apache2/conf.d/90-project-workspace.ini

# 4. Directories
sudo mkdir -p /var/lib/project-workspace/storage/files /var/lib/project-workspace/sessions /var/log/project-workspace
sudo chown -R www-data:www-data /var/lib/project-workspace /var/log/project-workspace
sudo chmod -R 750 /var/lib/project-workspace

# 5. Database (maintenance account for schema; restricted account for the app)
MIGRATE_DB_USER=admin MIGRATE_DB_PASS='...' php database/migrate.php
sudo mysql < deploy/mysql-restricted-user.sql     # after setting its password

# 6. Apache + TLS
sudo cp deploy/apache-vhost.conf /etc/apache2/sites-available/project-workspace.conf
sudo a2ensite project-workspace && sudo apache2ctl configtest && sudo systemctl reload apache2
sudo certbot --apache -d workspace.example.com

# 7. Logs, retention, backups
sudo cp deploy/logrotate.conf /etc/logrotate.d/project-workspace
```

Cron (as `www-data` or root):

```cron
0 2 * * * /var/www/project-workspace/deploy/backup.sh >> /var/log/project-workspace/backup.log 2>&1
0 3 * * * php /var/www/project-workspace/bin/purge-deleted.php >> /var/log/project-workspace/purge.log 2>&1
0 4 * * 0 php /var/www/project-workspace/bin/verify-storage.php --quick >> /var/log/project-workspace/verify.log 2>&1 || echo "storage check failed" | logger -t project-workspace
```

## Operations

- **Health check:** `GET /health` returns `200 {"status":"ok"}` when the database answers and storage is writable, otherwise `503 {"status":"fail"}` (the reason is logged as `health.failed`, never shown).
- **Maintenance mode:** `php bin/maintenance.php on` makes every request (and `/health`) answer 503 with `Retry-After: 300`; `off` ends it. The switch is the file `MAINTENANCE_FILE`.
- **Storage verification:** `php bin/verify-storage.php` (read-only) checks that every version and pending conflict upload has its payload with the recorded size and SHA-256, and lists orphan files; exit code 1 on problems. `--quick` skips hashing; `--delete-orphans` removes orphans older than one hour.
- **Compression:** the vhost compresses CSS/JS only (`a2enmod deflate`); HTML is not compressed on purpose (see `docs/SECURITY.md`).
- **Logs:** application JSON log at `LOG_PATH`; each line has a `request_id`; the error page itself shows no details.
- **Retention:** deleted projects are purged after `DELETED_RETENTION_DAYS`. Trash items are kept until deleted permanently unless `TRASH_RETENTION_DAYS` is set.
- **Upgrades:** `php bin/maintenance.php on` → back up → deploy code → `php database/migrate.php` → reload PHP → `php bin/maintenance.php off`. Asset URLs carry a version stamp, so browsers pick up new CSS/JS.
- **Release archives:** `php bin/build-release.php` produces a ZIP from an allowlist and refuses to include `.env`, payloads, logs or dumps.

## Backups and restore

`deploy/backup.sh` archives the storage directory **first** and then dumps the database (`--single-transaction`). Payloads are write-once, so every payload the dump refers to is in the archive, even if a file is purged from Trash while the backup runs. Restore the dump, then the storage archive, into the same `STORAGE_PATH` (payload paths are absolute in the database), then run `php bin/verify-storage.php`; orphans it lists are uploads that happened between the two backup steps. Run the backup and the purge at different times. Encrypt and copy backups off the server; a restore drill was performed locally only (see `docs/reports/`).

## Not covered by this guide

Monitoring/alerting, off-site backup automation, multiple web servers (sessions and storage are local), and email delivery.
