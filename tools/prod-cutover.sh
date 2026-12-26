#!/usr/bin/env bash
# Production cutover helper (backup cron + nginx candidate config).
#
# WARNING — DO NOT EXECUTE DURING M0 OR M1:
#   This script is a production operations helper only. Production cutover
#   is a Critical/Irreversible action requiring explicit Topu approval, a
#   verified backup, and a rollback plan (see docs/operations/PRODUCTION_CUTOVER.md).
#
# Usage:
#   tools/prod-cutover.sh --dry-run    # Default: validate env and print planned actions only
#   tools/prod-cutover.sh --execute    # Requires CONFIRM_PROD_CUTOVER=YES + interactive confirmation
#
# Required env vars (strictly validated against safe allowlists):
#   APP_DIR           Absolute path to the Laravel platform directory
#   APP_USER          Non-root POSIX system user owning the app directory
#   DB_NAME           Production MySQL database name ([A-Za-z0-9_]+)
#   BACKUP_DIR        Absolute path for daily gzipped SQL backups
#   STAGING_DOMAIN    Existing staging Nginx site FQDN
#   PROD_DOMAIN       Target production Nginx site FQDN
#   STAGING_DIR_SLUG  Directory slug used in staging Nginx config
#   PROD_DIR_SLUG     Directory slug used in production Nginx config
# Optional env vars:
#   BACKUP_RETENTION_DAYS  Positive integer days to keep backups (default: 7)
#   NGINX_SITES_DIR        Absolute Nginx sites-available dir (default: /etc/nginx/sites-available)
set -euo pipefail

MODE="dry-run"
if [[ $# -gt 1 ]]; then
  echo "Usage: $0 [--dry-run|--execute]" >&2
  exit 2
fi
if [[ $# -eq 1 ]]; then
  case "$1" in
    --dry-run) MODE="dry-run" ;;
    --execute) MODE="execute" ;;
    *)
      echo "Unknown option: $1. Usage: $0 [--dry-run|--execute]" >&2
      exit 2
      ;;
  esac
fi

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

validate_path() {
  local name="$1" val="$2"
  if [[ ! "$val" =~ ^/[A-Za-z0-9._/-]+$ ]] || [[ "$val" =~ (^|/)\.\.(/|$) ]]; then
    echo "Invalid $name: must be a clean absolute path without traversal or shell characters." >&2
    exit 1
  fi
}

validate_regex() {
  local name="$1" val="$2" pattern="$3" desc="$4"
  if [[ ! "$val" =~ $pattern ]]; then
    echo "Invalid $name: $desc" >&2
    exit 1
  fi
}

validate_path "APP_DIR" "$APP_DIR"
validate_path "BACKUP_DIR" "$BACKUP_DIR"
validate_path "NGINX_SITES_DIR" "$NGINX_SITES_DIR"
validate_regex "APP_USER" "$APP_USER" '^[a-z_][a-z0-9_-]{0,31}$' "must be a valid POSIX username."
validate_regex "DB_NAME" "$DB_NAME" '^[A-Za-z0-9_]{1,64}$' "must contain only letters, digits, and underscores (1-64 chars)."
validate_regex "BACKUP_RETENTION_DAYS" "$BACKUP_RETENTION_DAYS" '^[1-9][0-9]*$' "must be a positive integer."
validate_regex "STAGING_DOMAIN" "$STAGING_DOMAIN" '^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$' "must be a valid FQDN."
validate_regex "PROD_DOMAIN" "$PROD_DOMAIN" '^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$' "must be a valid FQDN."
validate_regex "STAGING_DIR_SLUG" "$STAGING_DIR_SLUG" '^[A-Za-z0-9._-]+$' "must contain only safe slug characters."
validate_regex "PROD_DIR_SLUG" "$PROD_DIR_SLUG" '^[A-Za-z0-9._-]+$' "must contain only safe slug characters."

if [[ "$STAGING_DOMAIN" == "$PROD_DOMAIN" ]]; then
  echo "Invalid configuration: STAGING_DOMAIN and PROD_DOMAIN must differ." >&2
  exit 1
fi

STAGING_CONF="${NGINX_SITES_DIR}/${STAGING_DOMAIN}"
PROD_CONF_NEW="${NGINX_SITES_DIR}/${PROD_DOMAIN}.new"

if [[ "$MODE" == "dry-run" ]]; then
  cat <<EOF
[DRY-RUN] Validation passed. No files or services were modified.
  APP_DIR               : ${APP_DIR}
  APP_USER              : ${APP_USER}
  DB_NAME               : ${DB_NAME}
  BACKUP_DIR            : ${BACKUP_DIR}
  BACKUP_RETENTION_DAYS : ${BACKUP_RETENTION_DAYS}
  STAGING_CONF (source) : ${STAGING_CONF}
  PROD_CONF (candidate) : ${PROD_CONF_NEW}
  SLUG_REPLACEMENT      : ${STAGING_DIR_SLUG} -> ${PROD_DIR_SLUG}

Planned actions under --execute (requires CONFIRM_PROD_CUTOVER=YES + interactive confirmation):
  1. Inspect non-secret runtime driver keys in ${APP_DIR}/.env as ${APP_USER}
  2. Write root-only backup config /etc/ai-sales-backup.env (mode 0600)
  3. Install static /usr/local/bin/ai-sales-backup.sh + /etc/cron.d/ai-sales-backup and run initial backup
  4. Render ${PROD_CONF_NEW} from ${STAGING_CONF} using literal (non-regex) replacement
EOF
  exit 0
fi

if [[ "${CONFIRM_PROD_CUTOVER:-}" != "YES" ]]; then
  echo "Refusing --execute: set CONFIRM_PROD_CUTOVER=YES after explicit owner approval." >&2
  exit 1
fi

if [[ ! -t 0 ]]; then
  echo "Refusing --execute: interactive terminal confirmation is required." >&2
  exit 1
fi

EXPECTED_PHRASE="CUTOVER ${PROD_DOMAIN}"
printf "Type '%s' to confirm production cutover preparation: " "$EXPECTED_PHRASE"
read -r REPLY_PHRASE
if [[ "$REPLY_PHRASE" != "$EXPECTED_PHRASE" ]]; then
  echo "Confirmation phrase did not match. Aborted without changes." >&2
  exit 1
fi

if [[ ! -d "$APP_DIR" ]]; then
  echo "APP_DIR does not exist: $APP_DIR" >&2
  exit 1
fi
if [[ ! -f "$STAGING_CONF" ]]; then
  echo "Staging Nginx config not found: $STAGING_CONF" >&2
  exit 1
fi

cd -- "$APP_DIR"
sudo -u "$APP_USER" grep -E '^(SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION|MAIL_MAILER|AI_PROVIDER)=' .env || true

# Write validated config separately (mode 0600) so the backup script itself contains zero interpolated variables.
{
  printf 'BACKUP_DIR=%q\n' "$BACKUP_DIR"
  printf 'DB_NAME=%q\n' "$DB_NAME"
  printf 'BACKUP_RETENTION_DAYS=%q\n' "$BACKUP_RETENTION_DAYS"
} | sudo tee /etc/ai-sales-backup.env >/dev/null
sudo chmod 0600 /etc/ai-sales-backup.env

sudo tee /usr/local/bin/ai-sales-backup.sh >/dev/null <<'EOS'
#!/usr/bin/env bash
set -euo pipefail
# shellcheck disable=SC1091
source /etc/ai-sales-backup.env
mkdir -p -- "$BACKUP_DIR"
mysqldump -- "$DB_NAME" | gzip > "${BACKUP_DIR}/${DB_NAME}-$(date +%Y%m%d).sql.gz"
find "$BACKUP_DIR" -maxdepth 1 -name '*.sql.gz' -mtime +"$BACKUP_RETENTION_DAYS" -delete
EOS

sudo chmod 0755 /usr/local/bin/ai-sales-backup.sh
printf '15 3 * * * root /usr/local/bin/ai-sales-backup.sh\n' | sudo tee /etc/cron.d/ai-sales-backup >/dev/null
sudo chmod 0644 /etc/cron.d/ai-sales-backup
sudo /usr/local/bin/ai-sales-backup.sh
ls -lh -- "$BACKUP_DIR"

# Literal fixed-string substitution via Python (avoids sed regex/delimiter interpolation).
STAGING_DOMAIN="$STAGING_DOMAIN" \
PROD_DOMAIN="$PROD_DOMAIN" \
STAGING_DIR_SLUG="$STAGING_DIR_SLUG" \
PROD_DIR_SLUG="$PROD_DIR_SLUG" \
python3 - "$STAGING_CONF" <<'PY' | sudo tee "$PROD_CONF_NEW" >/dev/null
import os, pathlib, sys
text = pathlib.Path(sys.argv[1]).read_text(encoding="utf-8")
text = text.replace(os.environ["STAGING_DOMAIN"], os.environ["PROD_DOMAIN"])
text = text.replace(os.environ["STAGING_DIR_SLUG"], os.environ["PROD_DIR_SLUG"])
sys.stdout.write(text)
PY

grep -E 'server_name|root|fastcgi_pass|ssl_certificate ' "$PROD_CONF_NEW" | head
