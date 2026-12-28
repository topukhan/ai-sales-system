# v2 Test Beside v1 — Steps for the Test Server

Approved by the Reviewer on 2026-12-28 for a test on 2026-12-29, at Topu's request. This is a test. It is not the approval of R2, not a release and not a cutover.

**Rules:** only the commit named in Notion LATEST, after R2 batch B2. Own folder, subdomain, database, `.env`, test Page and test Meta app. No real customers, no real payments. `main`, `sales` and `test-sales` stay as they are. Never write a token, password or `.env` value into Notion, GitHub or a chat.

**Rehearsed on 2026-12-28** with commit `00679aa` in containers with PHP 8.4.29, MariaDB 11.8 and nginx, without Redis and Node: migration, sign-up, channel, signed webhooks, worker, scheduler, inbox, password protection. **Not rehearsed:** the real server, systemd, cron, Certbot and Meta.

Names used below: subdomain `v2-test.topukhan.pro.bd`, folder `/var/www/projects/ai-sales-v2-test`, Linux user, database and database user `ai_sales_v2_test`.

## A. Prepare (can be done now)

**A1. Topu:** DNS record type A, name `v2-test`, same IP address as `test-sales`. Also a new test Page and a new test Meta app in development mode.

**A2. Check the server.** Stop if a line is not as described.
```bash
php -v | head -1                                   # 8.3 or newer
php -m | grep -E '^(pdo_mysql|mbstring|curl|openssl|bcmath|xml|pcntl)$'   # all seven
php -i | grep zend.exception_ignore_args           # On. Otherwise set it to On in the pool and CLI php.ini
dig +short v2-test.topukhan.pro.bd                 # the address of this server
ls -d /var/www/projects/ai-sales-v2-test           # must not exist yet
```

**A3. User, folder, database.** The database password is made here and goes only into the `.env`.
```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin ai_sales_v2_test
sudo mkdir -p /var/www/projects/ai-sales-v2-test/shared && cd /var/www/projects/ai-sales-v2-test
sudo sh -c 'umask 077; openssl rand -hex 24 > shared/db-password'
sudo sh -c 'mariadb <<SQL
CREATE DATABASE ai_sales_v2_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER "ai_sales_v2_test"@"127.0.0.1" IDENTIFIED BY "$(cat shared/db-password)";
CREATE USER "ai_sales_v2_test"@"localhost" IDENTIFIED BY "$(cat shared/db-password)";
GRANT ALL PRIVILEGES ON ai_sales_v2_test.* TO "ai_sales_v2_test"@"127.0.0.1", "ai_sales_v2_test"@"localhost";
SQL'
```

**A4. PHP pool** `/etc/php/8.4/fpm/pool.d/ai-sales-v2-test.conf`, then `sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm`:
```ini
[ai-sales-v2-test]
user = ai_sales_v2_test
group = ai_sales_v2_test
listen = /run/php/ai-sales-v2-test.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 30s
```

**A5. nginx** `/etc/nginx/sites-available/ai-sales-v2-test`. Everybody needs the password except Meta (`/webhooks/`) and the health check, because sign-up is open to anyone who reaches the page.
```nginx
map $request_uri $v2_test_auth { default "v2 test"; ~^/webhooks/ off; /up off; }
server {
    listen 80;
    server_name v2-test.topukhan.pro.bd;
    root /var/www/projects/ai-sales-v2-test/platform/public;
    index index.php;
    client_max_body_size 5m;
    auth_basic $v2_test_auth;
    auth_basic_user_file /etc/nginx/ai-sales-v2-test.htpasswd;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/ai-sales-v2-test.sock;
    }
    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known) { deny all; }
}
```
```bash
sudo sh -c 'printf "topu:%s\n" "$(openssl passwd -apr1)" > /etc/nginx/ai-sales-v2-test.htpasswd'   # asks for a password
sudo chown root:www-data /etc/nginx/ai-sales-v2-test.htpasswd && sudo chmod 640 /etc/nginx/ai-sales-v2-test.htpasswd
sudo ln -s /etc/nginx/sites-available/ai-sales-v2-test /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d v2-test.topukhan.pro.bd --redirect
```

## B. Install (only after B2, with the commit from LATEST)

**B1. Package.** GitHub, Actions, workflow `v2-test-package`, the run of exactly that commit, artifact `v2-test-package` (needs a GitHub login, kept for 7 days). The workflow `ci` of the same commit must be green. Copy both files to the server, then:
```bash
cd /var/www/projects/ai-sales-v2-test
sha256sum -c v2-test-<commit>.tar.gz.sha256 && sudo tar xzf v2-test-<commit>.tar.gz
cat platform/VERSION                               # the commit
sudo cp platform/.env.example shared/.env && sudo ln -s ../shared/.env platform/.env
```

**B2. Settings** in `shared/.env`. Everything not listed stays as in the example.
```ini
APP_ENV=staging
APP_DEBUG=false
APP_URL=https://v2-test.topukhan.pro.bd
APP_LEGACY_V1=false
LOG_STACK=daily
LOG_LEVEL=info
DB_HOST=127.0.0.1
DB_DATABASE=ai_sales_v2_test
DB_USERNAME=ai_sales_v2_test
DB_PASSWORD=<content of shared/db-password>
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
CACHE_STORE=database
META_APP_SECRET=<Topu types it: test app, App settings, Basic>
META_VERIFY_TOKEN=<made up, the same as in the test app>
AUTO_REPLY=off
```
**Never `APP_ENV=local`, never v1's database, Page token or app secret.** B2 may add settings; LATEST names them.

**B3. Start.**
```bash
cd /var/www/projects/ai-sales-v2-test
sudo chown -R ai_sales_v2_test:www-data platform
sudo chown -R ai_sales_v2_test:ai_sales_v2_test shared && sudo chmod 700 shared && sudo chmod 600 shared/.env
sudo rm -f shared/db-password
cd platform
grep -E '^DB_DATABASE=ai_sales_v2_test$' .env      # must print the line. Otherwise stop
sudo -u ai_sales_v2_test php artisan key:generate --force     # once only, never again
sudo -u ai_sales_v2_test php artisan migrate --force          # "Nothing to migrate" or an error: stop
sudo -u ai_sales_v2_test sh -c 'php artisan config:cache && php artisan route:cache && php artisan view:cache'
sudo -u ai_sales_v2_test php artisan messages:check           # says what is missing. Only works after migrate
```

**B4. Worker** `/etc/systemd/system/ai-sales-v2-test-worker.service`, then `sudo systemctl daemon-reload && sudo systemctl enable --now ai-sales-v2-test-worker`:
```ini
[Unit]
Description=AI Sales v2 test worker
After=network.target mariadb.service

[Service]
User=ai_sales_v2_test
WorkingDirectory=/var/www/projects/ai-sales-v2-test/platform
ExecStart=/usr/bin/php artisan queue:work --queue=default --sleep=1 --timeout=60 --max-time=3600 --memory=128
Restart=always
RestartSec=5
MemoryMax=256M

[Install]
WantedBy=multi-user.target
```
**Scheduler** `/etc/cron.d/ai-sales-v2-test`:
```cron
* * * * * ai_sales_v2_test cd /var/www/projects/ai-sales-v2-test/platform && /usr/bin/php artisan schedule:run >/dev/null 2>&1
```

**B5. Check.**
```bash
U=https://v2-test.topukhan.pro.bd
curl -so /dev/null -w '%{http_code}\n' $U/up                    # 200
curl -so /dev/null -w '%{http_code}\n' $U/login                 # 401 (password)
curl -so /dev/null -w '%{http_code}\n' -X POST $U/webhooks/messenger   # 403 (no signature)
curl -so /dev/null -w '%{http_code}\n' $U/.env                  # 401 or 403, never 200
systemctl is-active ai-sales-v2-test-worker                     # active
for s in sales test-sales; do curl -so /dev/null -w "$s %{http_code}\n" https://$s.topukhan.pro.bd; done   # as before
```

## C. Connect the test Page (Topu)
1. Open the subdomain, sign up, create business and shop.
2. Setup page: enter the **test** Page's ID and token there.
3. Test app, Messenger, Webhooks: address `https://v2-test.topukhan.pro.bd/webhooks/messenger` and the verify token. Subscribe the test Page.
4. Write to the test Page from an account that has a role in the test app. The message must appear in the inbox.

The list of things to try, including sending, follows with B2.

## D. A new version
While R2 is not finished its tables may still change, so a new version starts with an empty database. Accounts and chats of the test are lost, and the token has to be entered again.
```bash
sudo systemctl stop ai-sales-v2-test-worker && sudo mv /etc/cron.d/ai-sales-v2-test /root/ai-sales-v2-test.cron
cd /var/www/projects/ai-sales-v2-test && sudo mv platform platform.old
```
Then B1 without the `cp` (keep `shared/.env`, only create the link), B3 without `rm` and `key:generate`, and with `migrate:fresh --force` instead of `migrate --force`. Run it only if the `grep` printed the test database. Then `sudo systemctl reload php8.4-fpm`, start the worker, move the cron file back, repeat B5.

## E. Stop or remove
Stop at once, nothing is lost:
```bash
sudo systemctl disable --now ai-sales-v2-test-worker
sudo rm /etc/cron.d/ai-sales-v2-test /etc/nginx/sites-enabled/ai-sales-v2-test
sudo nginx -t && sudo systemctl reload nginx
```
v1 shares nothing with it except nginx, PHP and the MariaDB server, so nothing has to be restored. In the test app, remove the webhook. Removing the folder, database, user, pool and certificate comes only after Topu says the test is over.
