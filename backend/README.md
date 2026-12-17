# AVAAITOR — PHP Backend

Complete PHP 8.2+ / MySQL backend for the AVAAITOR crash-game frontend.

The frontend is a compiled Angular bundle that speaks **two** protocols:

| Channel | Protocol | Purpose |
| --- | --- | --- |
| Game | **SmartFoxServer 2X binary** over WebSocket (`/BlueBox/websocket`) | rounds, multiplier, bets, cash-out |
| Chat / init | **STOMP** over WebSocket | chat rooms, rain, challenges |

This backend implements both, plus a REST API for account and wallet
management, and a cron-driven round engine that keeps the game alive 24/7.

---

## 1. Requirements

| Component | Version | Notes |
| --- | --- | --- |
| PHP | 8.2+ (tested on 8.5) | extensions: `pdo_mysql`, `json`, `mbstring`, `sockets`, `openssl` |
| MySQL / MariaDB | 5.7+ / 10.3+ | `utf8mb4` required |
| Web server | Apache 2.4+ or Nginx | `mod_rewrite` for Apache |
| Cron | any | drives the round engine |

No Composer, no vendor directory — the backend is dependency-free.

---

## 2. Installation

### 2.1 Create the database

```sql
CREATE DATABASE avaaitor CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'avaaitor'@'localhost' IDENTIFIED BY 'change-me';
GRANT ALL PRIVILEGES ON avaaitor.* TO 'avaaitor'@'localhost';
FLUSH PRIVILEGES;
```

### 2.2 Configure

```bash
cp .env.example .env
```

Edit `.env`:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com
APP_KEY=<32+ random chars>

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=avaaitor
DB_USER=avaaitor
DB_PASS=change-me

JWT_SECRET=<64 random chars>
GAME_CURRENCY=BDT

WS_HOST=0.0.0.0
WS_PORT=9933
```

Generate secrets:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

### 2.3 Run the installer

```bash
php install.php
```

This creates all 12 tables and seeds the default settings plus two demo
accounts. It is idempotent — safe to re-run.

Default credentials (**change immediately**):

| Username | Password | Role |
| --- | --- | --- |
| `admin` | `Admin@12345` | admin |
| `player1` | `Player@12345` | player |

### 2.4 Point the web server at `public/`

**Apache** — `public/.htaccess` is already included. Ensure
`AllowOverride All` is set for the document root.

**Nginx**:

```nginx
server {
    listen 80;
    server_name your-domain.com;
    root /var/www/avaaitor/backend/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

Verify:

```bash
curl https://your-domain.com/api/health
```

---

## 3. Running the game 24/7

Three processes must stay alive. Use **systemd** (recommended) or `supervisord`.

### 3.1 Round engine (cron)

The engine is a state machine driven by ticks. It is **lock-protected**, so
running it from cron every minute is safe even if a tick overruns.

```cron
* * * * * cd /var/www/avaaitor/backend && php cron/engine.php >> storage/logs/engine.log 2>&1
* * * * * cd /var/www/avaaitor/backend && php cron/settle.php >> storage/logs/settle.log 2>&1
*/5 * * * * cd /var/www/avaaitor/backend && php cron/leaderboard.php >> storage/logs/leaderboard.log 2>&1
*/10 * * * * cd /var/www/avaaitor/backend && php cron/keepalive.php >> storage/logs/keepalive.log 2>&1
```

| Script | Purpose |
| --- | --- |
| `cron/engine.php` | advances round phases (betting → running → crashed → cooldown) |
| `cron/settle.php` | repairs stuck rounds, cancels stale bets, refunds orphans |
| `cron/leaderboard.php` | rebuilds the daily/weekly/all-time leaderboards |
| `cron/keepalive.php` | prunes sessions, expires chat bans, trims logs |

For sub-second multiplier smoothness, run the engine as a daemon instead:

```bash
php cron/engine.php --daemon
```

### 3.2 WebSocket gateway (systemd)

The gateway is a long-lived PHP process. It must **not** be served by Apache.

`/etc/systemd/system/avaaitor-ws.service`:

```ini
[Unit]
Description=AVAAITOR SFS2X WebSocket Gateway
After=network.target mysql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/avaaitor/backend
ExecStart=/usr/bin/php ws/sfs_server.php --host=0.0.0.0 --port=9933
Restart=always
RestartSec=3
StandardOutput=append:/var/www/avaaitor/backend/storage/logs/ws.log
StandardError=append:/var/www/avaaitor/backend/storage/logs/ws.log

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now avaaitor-ws
sudo systemctl status avaaitor-ws
```

### 3.3 Reverse proxy for WSS

Browsers require `wss://` on HTTPS pages. Proxy the gateway through Nginx:

```nginx
location /BlueBox/websocket {
    proxy_pass http://127.0.0.1:9933;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
}
```

---

## 4. Frontend configuration

The bundle fetches its runtime config from:

```
https://app-config.spribegaming.com/aviator/{operator}
```

To point it at this backend, serve your own config document at that path
(or override `appConfigPath` in the bundle) with:

```json
{
  "ws": {
    "host": "your-domain.com",
    "port": 443,
    "zone": "Avaaitor",
    "useSSL": true
  },
  "brandName": "AVAAITOR",
  "userWithOperator": true,
  "servers": [
    { "host": "your-domain.com", "port": 443, "useSSL": true }
  ]
}
```

The client then opens:

```
wss://your-domain.com/BlueBox/websocket?user=<id>&token=<jwt>&currency=BDT&lang=en&operator=avaaitor
```

---

## 5. REST API

Base URL: `https://your-domain.com/api`

All authenticated routes require `Authorization: Bearer <jwt>`.

### Public

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api` | service banner |
| GET | `/api/ping` | liveness probe |
| GET | `/api/health` | DB + engine health |
| GET | `/api/docs` | route catalogue |
| POST | `/api/auth/register` | create account |
| POST | `/api/auth/login` | obtain JWT |
| POST | `/api/auth/operator-login` | seamless operator login |
| GET | `/api/game/state` | current round snapshot |
| GET | `/api/game/init` | bootstrap payload (config, state, history) |
| GET | `/api/game/history` | recent crash points |
| GET | `/api/game/bets` | live bets in the current round |
| GET | `/api/game/leaderboard` | daily leaderboard |
| GET | `/api/game/verify/{roundNo}` | provably-fair proof |
| GET | `/api/chat/messages` | chat feed |

### Authenticated

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/auth/me` | current profile |
| POST | `/api/auth/refresh` | rotate JWT |
| POST | `/api/auth/logout` | revoke session |
| GET | `/api/wallet` | balance + lifetime counters |
| POST | `/api/wallet/deposit` | credit funds |
| POST | `/api/wallet/withdraw` | debit funds |
| GET | `/api/wallet/transactions` | ledger |
| POST | `/api/bet` | place a bet |
| POST | `/api/bet/cashout` | cash out |
| POST | `/api/bet/cancel` | cancel a pending bet |
| GET | `/api/bet/my` | current round bet |
| GET | `/api/bet/history` | settled bets |
| GET | `/api/chat/messages` | chat feed |
| POST | `/api/chat/messages` | send chat message |
| POST | `/api/chat/messages/{id}/like` | like a message |
| DELETE | `/api/chat/messages/{id}` | delete own message |

### Admin (`role=admin`)

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/admin/stats` | dashboard metrics |
| GET | `/api/admin/users` | user list |
| POST | `/api/admin/users/{id}/balance` | adjust balance |
| GET | `/api/admin/settings` | read runtime settings |
| PUT | `/api/admin/settings` | update runtime settings |
| POST | `/api/admin/engine/tick` | force one engine tick |
| POST | `/api/admin/engine/reset` | reset engine to idle |

---

## 6. Game mechanics

### Provably fair

Each round commits to a seed before betting opens:

```
server_seed      = 32 random bytes (hex)
server_seed_hash = sha256(server_seed)      ← published during betting
crash_point      = f(server_seed, client_seed, round_no)
```

After the round crashes, `server_seed` is revealed so players can verify
`sha256(server_seed) == server_seed_hash` and recompute the crash point.

### Crash point distribution

```
h = hmac_sha256(server_seed, client_seed:round_no)
e = 2^52
u = (first 52 bits of h) / e
crash = floor((1 - house_edge) / (1 - u) * 100) / 100
```

With `house_edge = 0.03` this yields a ~3% house edge and a 1.00 floor.

### Multiplier growth

```
multiplier(t) = e^(growth_rate * t)
```

`growth_rate` defaults to `0.06`, so the multiplier doubles every ~11.5 s.

### Round phases

```
idle → betting (7s) → running → crashed → cooldown (3s) → betting → …
```

All phase timings are runtime-tunable via `PUT /api/admin/settings`.

---

## 7. Runtime settings

Stored in the `settings` table, editable from the admin API without a restart:

| Key | Default | Description |
| --- | --- | --- |
| `game.betting_seconds` | 7 | betting window length |
| `game.round_cooldown_seconds` | 3 | pause after a crash |
| `game.growth_rate` | 0.06 | multiplier growth coefficient |
| `game.house_edge` | 0.03 | house edge (0.03 = 3%) |
| `game.max_multiplier` | 1000 | hard cap |
| `game.min_bet` | 10 | minimum stake |
| `game.max_bet` | 10000 | maximum stake |
| `game.min_cashout` | 1.01 | minimum auto cash-out |
| `engine.enabled` | 1 | master switch |
| `engine.maintenance` | 0 | maintenance mode |

---

## 8. Testing

```bash
bash tests/run_all.sh              # every suite (auto-starts engine + gateway)
bash tests/run_all.sh --no-engine  # skip suites needing live processes
```

| Suite | File | Covers |
| --- | --- | --- |
| 0 | — | PHP syntax lint across all files |
| 1 | `tests/codec_test.php` | SFS2X binary codec, packet framing, UTF-8 |
| 2 | `tests/sfs_protocol_test.php` | handler map, request/response contract |
| 2b | `tests/wallet_test.php` | ledger invariants (`total_bet` / `total_win`) |
| 3 | `tests/engine_live.php` | round state machine against a live DB |
| 4 | `tests/sfs_integration_test.php` | full client handshake → bet → cash-out |

Individual suites:

```bash
php tests/codec_test.php
php tests/wallet_test.php
php tests/engine_live.php
```

---

## 9. Directory layout

```
backend/
├── public/            web root (index.php, .htaccess)
├── config/            config.php, routes.php
├── app/
│   ├── Core/          App, Config, Database, Router, Request, Response,
│   │                  Jwt, Auth, Validator, Logger, Settings, RateLimiter,
│   │                  SqlRunner
│   ├── Game/          ProvablyFair, WalletService, RoundEngine
│   └── Controllers/   Auth, Game, Bet, Wallet, Chat, Leaderboard, Admin
├── ws/                SFS2X gateway (ByteBuffer, SfsType, SfsObject,
│                      SfsCodec, Frame, Stomp, SfsServer, SfsGameHandler)
├── cron/              engine, settle, keepalive, leaderboard
├── database/          schema.sql, seed.sql
├── tests/             test suites + run_all.sh
├── storage/logs/      runtime logs
├── install.php        one-click installer
└── .env.example
```

---

## 10. Operations

### Health check

```bash
curl -s https://your-domain.com/api/health | php -r 'print_r(json_decode(stream_get_contents(STDIN), true));'
```

### Engine status

```bash
php cron/engine.php --status
```

### Reset a stuck round

```bash
php cron/settle.php
```

`settle.php` automatically:

- settles rounds stuck in `running` past their crash point
- cancels rounds stuck in `betting` past their window
- refunds bets orphaned on finished rounds
- clears stale engine locks

### Logs

```bash
tail -f storage/logs/engine.log
tail -f storage/logs/ws.log
```

### Backup

```bash
mysqldump -u avaaitor -p avaaitor | gzip > backup-$(date +%F).sql.gz
```

---

## 11. Security checklist

- [ ] `APP_DEBUG=false` in production
- [ ] `APP_KEY` and `JWT_SECRET` are unique 32+ byte random values
- [ ] Database user has no `GRANT` privileges
- [ ] HTTPS enforced; `wss://` for the gateway
- [ ] `storage/` is not web-accessible
- [ ] `.env` is not web-accessible
- [ ] Default `admin` / `player1` passwords changed
- [ ] Rate limiting enabled (built in: 60 req/min per IP)
- [ ] Firewall blocks direct access to port 9933

---

## 12. Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| `Connection refused` on DB | MySQL not running | `systemctl start mysql` |
| Multiplier frozen at 1.00 | DB timezone ≠ UTC | the backend pins the session to UTC; verify `SELECT @@session.time_zone` |
| Gateway exits immediately | DB unreachable | check `storage/logs/ws.log` |
| `Betting is closed` | wrong phase | wait for the betting window |
| Rounds never advance | cron not installed | add the crontab entries |
| `Invalid algorithm` on register | PHP < 8.4 mismatch | already fixed — uses `PASSWORD_BCRYPT` correctly |
| Frontend shows no rounds | config points elsewhere | serve your own `app-config` document |
