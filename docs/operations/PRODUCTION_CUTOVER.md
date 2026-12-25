# Production Cutover Plan — Python demo → Laravel platform

Status: PLAN ONLY. Nothing here is executed. Production
(sales.topukhan.pro.bd) stays untouched until Topu approves cutover.
Scaffold/staging ready ≠ deploy (AGENTS.md rules 3, 7).

## Current production (do not disturb)
- Python prototype: `/var/www/projects/ai-sales-system`, systemd
  `ai-sales.service`, 127.0.0.1:8765, nginx reverse proxy + HTTPS.
- Runtime data only on VPS: `data.db`, `catalog.json`, `config.json`,
  `log.jsonl`, `.env` (secrets). Never in git.
- Staging (already live, separate): test-sales.topukhan.pro.bd,
  `/var/www/projects/ai-sales-staging/platform`, MariaDB
  `ai_sales_staging`, php-fpm pool `ai-sales-staging`
  (`/run/php/ai-sales-staging.sock`), own `.env`/APP_KEY, Certbot HTTPS.

## Preconditions (all must hold before cutover day)
1. Topu's explicit cutover approval + chosen window (low-traffic time).
2. CI green on the exact commit to deploy (tests + MySQL migrate + build).
3. Security audit report closed for P0/P1; P2 list reviewed by Topu.
4. Owner decisions below resolved or explicitly deferred.
5. Rollback rehearsed on staging (nginx switch back + service check).
6. Backup restore tested once (BACKUP_AND_RECOVERY.md: recovery is
   verified only by an actual restore test).

## Step 1 — Backup (before any production change)
Timestamped directory on VPS, e.g. `/root/backups/ai-sales-YYYYMMDD-HHMM/`:
- Python code + runtime data: whole `/var/www/projects/ai-sales-system`
  including `.env`, `data.db`, `catalog.json`, `config.json`, `log.jsonl`.
- nginx site config for sales.topukhan.pro.bd + TLS cert paths noted
  (certs stay in place; do not move/delete).
- systemd unit `ai-sales.service` file copy.
- Checksums file (`sha256sum`) for the backup contents.
- Verify: list backup, checksum check passes, Python service still
  active, https://sales.topukhan.pro.bd returns 200.

## Step 2 — Build Laravel production beside the demo (no switch yet)
Separate everything, mirroring staging isolation:
- Dir: `/var/www/projects/ai-sales-production/platform`
  (never overwrite Python dir/service/port 8765/nginx/runtime data).
- DB: MariaDB `ai_sales_production`, own user; password only on server
  (root-only file, chmod 600), never chat/memory/repo.
- php-fpm pool `ai-sales-production` (user topu, own socket,
  ondemand, max_children sized for 2 GB RAM VPS).
- `.env` on server only, chmod 600: APP_ENV=production, APP_DEBUG=false,
  own APP_KEY, DB mysql, session/cache/queue database,
  FILESYSTEM_DISK=local (S3-compatible switchable), AI_PROVIDER +
  GEMINI_API_KEY only if Topu supplies a key, MAIL_* only if SMTP decided.
- Deploy same method as staging: build locally, rsync `platform/`
  (vendor+build; exclude node_modules/.env/storage/logs), chown topu,
  chmod 755 dirs + a+rX public, `php artisan migrate --force`,
  config/route/view cache.
- Health check before switch: `php artisan test` against sqlite memory
  on VPS copy, `/up` 200 via temporary host header or staging-style
  test vhost, login/register/widget.js 200, register+dashboard smoke,
  widget conversation round-trip with FakeProvider (or Gemini if keyed).
- Python demo still serving sales.topukhan.pro.bd throughout this step.

## Step 3 — Switch (the only production-visible change)
1. nginx: point sales.topukhan.pro.bd site root to Laravel
   `platform/public` + php-fpm production socket; keep the old
   reverse-proxy site file as `.bak` beside it (instant rollback).
2. `nginx -t` must pass before reload; reload (not restart).
3. TLS: existing certificate for the domain stays valid — no DNS change
   needed (same VPS, same domain). DNS only changes if the host changes.
4. Python `ai-sales.service` keeps running untouched during the
   observation window; stopping it is a separate later decision.

## Step 4 — Verification checklist (immediately after switch)
- [ ] https://sales.topukhan.pro.bd → 302 login, login/register 200
- [ ] `/up` 200, `/widget.js` 200, no 500s in Laravel + nginx error logs
- [ ] Register merchant → dashboard → add product → create widget
- [ ] Widget on a test origin: bootstrap, message, AI reply, merchant
      reply visible in widget, order propose → customer confirm →
      merchant confirm
- [ ] Cross-tenant spot check (second merchant cannot see first's data)
- [ ] Password reset mail path behaves (log driver or SMTP per decision)
- [ ] Other sites on VPS unaffected; RAM/disk within limits
- [ ] Visual check mobile 390px + desktop overflow 0 (rule 13)

## Rollback
Trigger: any checklist failure that cannot be fixed within the window,
5xx rate above noise, data/tenant isolation doubt, or Topu says stop.
Steps (minutes, no data loss — Python data was never touched):
1. Restore nginx `.bak` site (reverse proxy to 127.0.0.1:8765).
2. `nginx -t` + reload.
3. Verify Python demo 200 + chat round-trip.
4. Laravel production dir/DB left in place for diagnosis; fix forward
   on staging, re-approve before any second attempt.
Note: merchant data created in Laravel during the window stays in
`ai_sales_production` DB; it is not merged into the Python demo.

## After cutover (separate decisions, not automatic)
- Observation window length, then stop/archive Python service + data.
- Backup schedule for Laravel DB/files (frequency/retention decision).
- Monitoring/alerts, queue worker if async jobs are introduced.

## Owner decisions needed (Topu)
1. Cutover approval + window.
2. SMTP provider/credentials for password-reset mail (log driver until then).
3. Gemini API key for live AI (FakeProvider until then) + cost limits.
4. Meta test assets (own Facebook Page/app) before Messenger adapter.
5. Order policy: COD, delivery charge, delivery info collection, stock.
6. Backup frequency/retention (open since M0).
7. Fate of Python demo data (archive only, or import catalog).
