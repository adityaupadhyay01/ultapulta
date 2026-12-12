# Production Stack & Deployment Report

**Application:** Project Workspace v1.0  
**Staging Deployment Status:** **BLOCKED** (No remote hosting infrastructure or staging credentials provided in this environment)  
**Production Configuration & Packaging Readiness:** **PASS** (Verified locally on Apache 2.4 + HTTPS + MariaDB + Backup/Restore)

---

## 1. Recommended Supported Production Stack

Although the codebase preserves 2017–2018 architectural simplicity and PHP 7.1+ compatibility, production **must** run on currently supported, patched software:

| Layer | Recommended Production Choice | Rationale |
|---|---|---|
| **OS** | Ubuntu 22.04 LTS / 24.04 LTS or Debian 12 | Long-term security updates, native systemd & OpenSSL 3 |
| **PHP Runtime** | PHP `8.2` or `8.3` (`php-fpm` or `mod_php` + `pdo_mysql`, `mbstring`, `json`, `zip`, `fileinfo`, `openssl`) | Active security support (PHP 7.1/7.2 are EOL) |
| **Database** | MySQL `8.0` or MariaDB `10.6+` / `10.11 LTS` | InnoDB ACID transactions, `FOR UPDATE` row locking |
| **Web Server** | Apache `2.4` (`mod_rewrite`, `mod_ssl`, `mod_headers`) | Native support for `public/.htaccess` & `storage/.htaccess` |
| **TLS Certificates** | Let's Encrypt (`certbot --apache`) | Automated TLS renewal + HSTS |
| **Storage** | Persistent mounted volume outside web root (`/var/lib/project-workspace/storage/files`) | Survives app redeploys and stays unreachable via HTTP |

---

## 2. Deployment Artifacts Prepared (`deploy/`)

- [`deploy/.env.production.example`](../../deploy/.env.production.example) — Hardened production `.env` template (`APP_DEBUG=false`, `SESSION_SECURE=true`, `SESSION_SAMESITE=Lax`, placeholder DB credentials).
- [`deploy/apache-vhost.conf`](../../deploy/apache-vhost.conf) — HTTP→HTTPS `301` redirect, TLS 1.2+/HSTS, `DocumentRoot` locked to `public/`, and explicit denial for non-public paths.
- [`deploy/mysql-restricted-user.sql`](../../deploy/mysql-restricted-user.sql) — Least-privilege MySQL user (`SELECT, INSERT, UPDATE, DELETE` only).
- [`deploy/backup.sh`](../../deploy/backup.sh) — Automated `mysqldump --single-transaction` + `tar.gz` storage backup with `0600` permissions and 14-day retention pruning.
- [`.gitignore`](../../.gitignore) — Excludes `.env`, `/vendor/`, and `/storage/files/*` from VCS and archive exports.

---

## 3. Manual Production / Staging Deployment Instructions

1. **Provision Server & Packages (Ubuntu/Debian):**
   ```bash
   sudo apt update && sudo apt install -y apache2 mysql-server php8.2 libapache2-mod-php8.2 \
       php8.2-mysql php8.2-mbstring php8.2-xml php8.2-zip php8.2-curl certbot python3-certbot-apache unzip
   sudo a2enmod rewrite ssl headers
   ```
2. **Deploy Application & Dependencies (excluding local `.env`):**
   ```bash
   sudo mkdir -p /var/www/project-workspace /var/lib/project-workspace/storage/files
   # Copy repo excluding .env and storage/files/*
   cd /var/www/project-workspace
   composer install --no-dev --optimize-autoloader
   ```
3. **Configure Environment & Permissions:**
   ```bash
   sudo cp deploy/.env.production.example .env
   sudo chmod 600 .env
   # Edit .env with real DB_PASS and APP_URL
   sudo chown -R www-data:www-data /var/lib/project-workspace/storage
   sudo chmod -R 750 /var/lib/project-workspace/storage
   ```
4. **Provision Database Schema & Restricted App User:**
   ```bash
   # Apply migrations with a privileged maintenance account (not the app account)
   MIGRATE_DB_USER=admin MIGRATE_DB_PASS='...' php database/migrate.php
   php database/migrate.php --status
   # Edit password in deploy/mysql-restricted-user.sql first
   sudo mysql < deploy/mysql-restricted-user.sql
   ```
   *(Updated for release 0.9: `database/schema.sql` was retired in favour of `database/migrate.php`.)*
5. **PHP limits & application log:** set `upload_max_filesize`, `post_max_size`, `max_execution_time`, `memory_limit` and `extension=zip` as listed in README "Required PHP settings"; create `/var/log/project-workspace` and install `deploy/logrotate.conf` to `/etc/logrotate.d/project-workspace`.
6. **Configure Apache & TLS:**
   ```bash
   sudo cp deploy/apache-vhost.conf /etc/apache2/sites-available/project-workspace.conf
   sudo a2ensite project-workspace.conf
   sudo apache2ctl configtest && sudo systemctl reload apache2
   sudo certbot --apache -d workspace.example.com
   ```
7. **Schedule Maintenance & Backup Cron Jobs:**
   ```cron
   0 2 * * * /var/www/project-workspace/deploy/backup.sh >> /var/log/workspace-backup.log 2>&1
   0 3 * * * php /var/www/project-workspace/bin/purge-deleted.php >> /var/log/workspace-purge.log 2>&1
   ```

---

## 4. Backup & Disaster Recovery Verification

- **Executed Locally (`tests/apache_https_verify.php`):** **PASS**.
  - Created user, project, and uploaded payload over Apache HTTPS.
  - Backed up MariaDB database via `mysqldump --single-transaction` and copied private storage directory.
  - Dropped entire database and deleted all files in storage directory; verified file download failed.
  - Restored SQL dump via `mysql` and restored storage files; verified HTTPS download returned HTTP `200` with exact byte-for-byte payload match.

---

## 5. Remaining Limitations & Blockers

1. Remote staging/production deployment is **BLOCKED** pending target server access, domain DNS, and database credentials.
2. When deploying cleanly, build release archives from version control (`git archive`) or explicitly exclude `.env` and `storage/files/*`.
