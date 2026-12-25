#!/bin/bash
set -e
cd /var/www/projects/ai-sales-prod/platform
sudo -u topu grep -E '^(SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION|MAIL_MAILER|AI_PROVIDER)' .env || true
sudo tee /usr/local/bin/ai-sales-backup.sh >/dev/null <<'EOS'
#!/bin/bash
set -e
D=/var/backups/ai-sales/daily; mkdir -p $D
mysqldump ai_sales_prod | gzip > $D/ai_sales_prod-$(date +%Y%m%d).sql.gz
find $D -name "*.sql.gz" -mtime +7 -delete
EOS
sudo chmod +x /usr/local/bin/ai-sales-backup.sh
echo '15 3 * * * root /usr/local/bin/ai-sales-backup.sh' | sudo tee /etc/cron.d/ai-sales-backup >/dev/null
sudo /usr/local/bin/ai-sales-backup.sh && ls -lh /var/backups/ai-sales/daily/
sudo sed -e 's/test-sales.topukhan.pro.bd/sales.topukhan.pro.bd/g' -e 's/ai-sales-staging/ai-sales-prod/g' /etc/nginx/sites-available/test-sales.topukhan.pro.bd | sudo tee /etc/nginx/sites-available/sales.topukhan.pro.bd.new >/dev/null
grep -E 'server_name|root|fastcgi_pass|ssl_certificate ' /etc/nginx/sites-available/sales.topukhan.pro.bd.new | head
