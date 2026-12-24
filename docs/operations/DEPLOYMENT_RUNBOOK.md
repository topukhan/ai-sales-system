# Deployment Runbook
Current demo: VPS /var/www/projects/ai-sales-system, systemd ai-sales.service
(python3 server.py, 127.0.0.1:8765), nginx reverse proxy + HTTPS for
sales.topukhan.pro.bd. Deploy today is manual file copy + service restart;
secrets in VPS .env only. Verify: service active, HTTPS 200, chat round-trip,
other sites unaffected. Rollback: restore previous file backup + restart.
M0 does not change production. Product deployment pipeline is post-M0.
