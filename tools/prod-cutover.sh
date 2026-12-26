#!/usr/bin/env bash
# Production cutover helper (backup cron + nginx candidate config).
# All environment-specific paths, users, database names, and domains must be
# supplied via environment variables — never hardcoded in this repository.
#
# Required env vars:
#   APP_DIR           Absolute path to the Laravel platform directory
#   APP_USER          Non-root system user owning the app directory
#   DB_NAME           Production MySQL database name
#   BACKUP_DIR        Directory for daily gzipped SQL backups
#   STAGING_DOMAIN    Existing staging Nginx site filename / server_name
#   PROD_DOMAIN       Target production Nginx site filename / server_name
#   STAGING_DIR_SLUG  Directory slug used in staging Nginx config
#   PROD_DIR_SLUG     Directory slug used in production Nginx config
# Optional env vars:
#   BACKUP_RETENTION_DAYS  Days to keep daily backups (default: 7)
#   NGINX_SITES_DIR        Nginx sites-available directory (default: /etc/nginx/sites-available)
set -euo pipefail

: "${APP_DIR:?Set APP_DIR (e.g. /var/www/app/platform)}"
: "${APP_USER:?Set APP_USER}"
: "${DB_NAME:?Set DB_NAME}"
: "${BACKUP_DIR:?Set BACKUP_DIR (e.g. /var/backups/app/daily)}"
: "${STAGING_DOMAIN:?Set STAGING_DOMAIN}"
: "${PROD_DOMAIN:?Set PROD_DOMAIN}"
: "${STAGING_DIR_SLUG:?Set STAGING_DIR_SLUG}"
: "${PROD_DIR_SLUG:?Set PROD_DIR_SLUG}"

BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-7}"
NGINX_SITES_DIR="${NGINX_SITES_DIR:-/etc/nginx/sites-available}"

cd "$APP_DIR"
sudo -u "$APP_USER" grep -E '^(SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION|MAIL_MAILER|AI_PROVIDER)=' .env || true

sudo tee /usr/local/bin/ai-sales-backup.sh >/dev/null <<EOS
#!/usr/bin/env bash
set -euo pipefail
mkdir -p "${BACKUP_DIR}"
mysqldump "${DB_NAME}" | gzip > "${BACKUP_DIR}/${DB_NAME}-\$(date +%Y%m%d).sql.gz"
find "${BACKUP_DIR}" -name "*.sql.gz" -mtime +"${BACKUP_RETENTION_DAYS}" -delete
EOS

sudo chmod +x /usr/local/bin/ai-sales-backup.sh
echo '15 3 * * * root /usr/local/bin/ai-sales-backup.sh' | sudo tee /etc/cron.d/ai-sales-backup >/dev/null
sudo /usr/local/bin/ai-sales-backup.sh && ls -lh "$BACKUP_DIR"

sudo sed \
  -e "s|${STAGING_DOMAIN}|${PROD_DOMAIN}|g" \
  -e "s|${STAGING_DIR_SLUG}|${PROD_DIR_SLUG}|g" \
  "${NGINX_SITES_DIR}/${STAGING_DOMAIN}" \
  | sudo tee "${NGINX_SITES_DIR}/${PROD_DOMAIN}.new" >/dev/null

grep -E 'server_name|root|fastcgi_pass|ssl_certificate ' "${NGINX_SITES_DIR}/${PROD_DOMAIN}.new" | head
