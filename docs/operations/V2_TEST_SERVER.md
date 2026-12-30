# v2 Test on `test-sales` — Steps for the Server

> **These steps install the R2 test only** (Messenger without AI answers or orders). They do not install R3 or R4.
>
> **R4 would additionally need:**
> - A package built from the chosen R4 commit: the `v2-test-package` workflow runs only on `r2/messenger-delivery`.
> - A new empty database (section D, `migrate:fresh`): R3 and R4 changed the tables.
> - `AUTO_REPLY=ai`, each shop's own Gemini key saved on its setup page, and outbound HTTPS to Gemini. `AI_TURN_SECONDS` is in `.env.example`.
> - For payment pictures: outbound HTTPS to `fbcdn.net` and `fbsbx.com` (an assumption to check), and writable `platform/storage`. Section D moves `platform` aside, so saved pictures do not come along.
> - Payment accounts and charges set in the shop's setup.
> - Topu's word before it is done. Not rehearsed.


**Decided by Topu on 2026-12-28:** v2 is tested on `test-sales.topukhan.pro.bd` itself on 2026-12-29. No new subdomain and no DNS change. Topu may connect the existing Page after signing up. This replaces two conditions of the Reviewer (separate subdomain, separate test Page). The others stay: only after R2 batch B2, new empty database, own credentials, no real customers or payments, `main` and `sales` untouched, easy to undo. It is not the approval of R2, not a release and not a cutover.

**How:** v2 gets its own folder, database and `.env`. Only nginx is switched. The v1 test installation in `ai-sales-staging` and its database `ai_sales_staging` stay complete, so going back is one file. **Never point v2 at v1's database and never copy v2 over v1's folder.** Only the commit named in Notion LATEST is installed. Never write a token, password or `.env` value into Notion, GitHub or a chat.

**Rehearsed on 2026-12-28** with commit `d53e5c8` in containers with PHP 8.4.29, MariaDB 11.8 and nginx, without Redis and Node: migration, sign-up, connecting a page, signed webhooks, worker, scheduler, inbox and sending. A local server stood in for Meta. **Not rehearsed:** the real server and its nginx file, systemd, cron and Meta.

Names used below: folder `/var/www/projects/ai-sales-v2-test`, Linux user, database and database user `ai_sales_v2_test`.

## A. Prepare (can be done now)

**A1. Check the server.** Stop if a line is not as described.
```bash
php -v | head -1                                   # 8.3 or newer
php -m | grep -E '^(pdo_mysql|mbstring|curl|openssl|bcmath|xml|pcntl)$'   # all seven
php -i | grep zend.exception_ignore_args           # On. Otherwise set it to On in the pool and CLI php.ini
ls -d /var/www/projects/ai-sales-v2-test           # must not exist yet
```

**A2. User, folder, database.** The database password is made here and goes only into the `.env`.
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

**A3. PHP pool** `/etc/php/8.4/fpm/pool.d/ai-sales-v2-test.conf`, then `sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm`:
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

## B. Install (only after B2, with the commit from LATEST)

**B1. Package.** GitHub, Actions, workflow `v2-test-package`, the run of exactly that commit, artifact `v2-test-package` (needs a GitHub login, kept for 7 days). This takes the place of a `git pull`, because the server has no Node to build the screens. It is built from the branch `r2/messenger-delivery`. The workflow `ci` of the same commit must be green. Copy both files to the server, then:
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
APP_URL=https://test-sales.topukhan.pro.bd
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
META_APP_ID=<App ID of the Meta app that is used for the test, not a secret>
META_APP_SECRET=<secret of the Meta app that is used for the test, see C>
META_VERIFY_TOKEN=<made up, the same as in that Meta app>
AUTO_REPLY=off
```
**Never `APP_ENV=local`, never v1's database or `APP_KEY`.** After every change in `.env`: `php artisan config:cache` as in B3, then `sudo systemctl restart ai-sales-v2-test-worker`.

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

**B5. Switch `test-sales` to v2.** The certificate stays.
```bash
F=$(readlink -f "$(sudo grep -RlE 'server_name[^;]*test-sales\.topukhan\.pro\.bd' /etc/nginx/sites-enabled | head -1)"); echo "$F"
sudo cp "$F" /root/test-sales.nginx.v1
sudo sed -i 's|/ai-sales-staging/platform/public|/ai-sales-v2-test/platform/public|g; s|ai-sales-staging\.sock|ai-sales-v2-test.sock|g' "$F"
sudo diff /root/test-sales.nginx.v1 "$F"           # only the root and fastcgi_pass lines. Otherwise put the copy back and stop
sudo nginx -t && sudo systemctl reload nginx
```

**B6. Check.** If one line differs, go back as in E.
```bash
U=https://test-sales.topukhan.pro.bd
curl -so /dev/null -w '%{http_code}\n' $U/up                    # 200
curl -so /dev/null -w '%{http_code}\n' $U/register              # 200
curl -so /dev/null -w '%{http_code}\n' -X POST $U/webhooks/messenger   # 403 (no signature)
curl -so /dev/null -w '%{http_code}\n' $U/.env                  # 403 or 404, never 200
systemctl is-active ai-sales-v2-test-worker                     # active
curl -so /dev/null -w '%{http_code}\n' https://sales.topukhan.pro.bd   # as before
```

## C. Connect the Page (Topu)
1. In the Meta app: note App ID and app secret for step B2. Messenger, Webhooks: address `https://test-sales.topukhan.pro.bd/webhooks/messenger` and the verify token. This works only after part B.
2. Sign up on `test-sales` and create business and shop. Accounts of v1 do not exist in v2.
3. On the setup page enter Page ID and Page token. **The token must be made in the same Meta app** whose ID is in `.env`, with `pages_messaging`, `pages_manage_metadata` and `pages_show_list`. A token of v1's app is refused.
4. v2 asks Meta whether the token belongs to the Page and subscribes the Page itself. The setup page and `php artisan messages:check` say what is wrong.

**Which Meta app?** One app sends the messages of its Pages to one address only.

| | What happens |
|---|---|
| **New app in development mode, existing Page** (recommended) | `sales` keeps working. v2 should get only messages of people with a role in the new app, so no real customers |
| Existing app, webhook address changed to `test-sales` | `sales` gets **no** messages any more, and those of **real customers** come to v2. Not without a clear word from Topu at that moment |
| New app, new Page | Cleanest for automatic replies, see below |

**Automatic replies on the existing Page:** v1 answers the same message there. v2 will treat that as an answer by the Page owner and hold back its own. Replies written by a person in v2's inbox can be tested. For automatic replies use a new Page.

What is said here about Meta comes from its documentation and was not tried.

### What to try
Write from an account that has a role in the Meta app. Note time, what you did and what you saw.

| # | Do | Expect |
|---|---|---|
| 1 | Write "Hello" to the Page | It is in the v2 inbox within seconds, once |
| 2 | Take over, answer in the v2 inbox | Arrives once in Messenger. The inbox says Sent, then Delivered or Read |
| 3 | Send a picture and a voice message | The inbox names the type |
| 4 | Answer from Facebook's own inbox | Appears in the v2 inbox, once |
| 5 | Enter a wrong token | Refused with a reason, the old connection stays |
| 6 | Close the chat, write again | A new chat |
| 7 | Only on a new Page: `AUTO_REPLY=fixed`, `AUTO_REPLY_TEXT="Test"`, then three quick messages | One reply after about 6 seconds |
| 8 | Stop the worker, write, start it after 2 minutes | The message arrives late, once |

Switch off Facebook's own instant replies for the Page: v2 would take them for answers by a person. Not part of this test: AI answers (R3), orders (R4), WhatsApp (R6).

## D. A new version
While R2 is not finished its tables may still change, so a new version starts with an empty database. Accounts and chats of the test are lost, and the token has to be entered again.
```bash
sudo systemctl stop ai-sales-v2-test-worker && sudo mv /etc/cron.d/ai-sales-v2-test /root/ai-sales-v2-test.cron
cd /var/www/projects/ai-sales-v2-test && sudo mv platform "platform.$(date +%s)"
```
Then B1 without the `cp` (keep `shared/.env`, only create the link), B3 without `rm` and `key:generate`, and with `migrate:fresh --force` instead of `migrate --force`. Run it only if the `grep` printed the test database. Then `sudo systemctl reload php8.4-fpm`, start the worker, move the cron file back, repeat B6. nginx needs no change.

## E. Back to v1
```bash
F=$(readlink -f "$(sudo grep -RlE 'server_name[^;]*test-sales\.topukhan\.pro\.bd' /etc/nginx/sites-enabled | head -1)")
sudo cp /root/test-sales.nginx.v1 "$F" && sudo nginx -t && sudo systemctl reload nginx
sudo systemctl disable --now ai-sales-v2-test-worker
sudo rm /etc/cron.d/ai-sales-v2-test
```
`test-sales` shows v1 again, with its old accounts and data. Remove the webhook in the Meta app used for the test. The folder, database, user and pool of v2 are removed only after Topu says the test is over.
