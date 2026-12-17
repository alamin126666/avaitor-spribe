<?php
/**
 * AVAAITOR — Central configuration
 * Copy to config/config.php and edit for your server.
 */

return [
    'app' => [
        'name'        => 'AVAAITOR',
        'env'         => getenv('APP_ENV') ?: 'production',
        'debug'       => (bool)(getenv('APP_DEBUG') ?: false),
        'url'         => getenv('APP_URL') ?: 'http://localhost:8080',
        'timezone'    => 'UTC',
        'key'         => getenv('APP_KEY') ?: 'change-me-32-char-secret-key-here!!',
        'version'     => '1.0.0',
    ],

    'db' => [
        'host'     => getenv('DB_HOST') ?: '127.0.0.1',
        'port'     => (int)(getenv('DB_PORT') ?: 3306),
        'database' => getenv('DB_NAME') ?: 'avaaitor',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
        'options'  => [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ],
    ],

    'jwt' => [
        'secret'      => getenv('JWT_SECRET') ?: 'change-me-jwt-secret-please-rotate',
        'issuer'      => 'avaaitor',
        'ttl'         => 86400 * 7,   // 7 days
        'refresh_ttl' => 86400 * 30,  // 30 days
        'algo'        => 'HS256',
    ],

    'game' => [
        'currency'          => getenv('GAME_CURRENCY') ?: 'BDT',
        'currency_symbol'   => getenv('GAME_CURRENCY_SYMBOL') ?: '৳',
        'currency_precision' => 2,
        'betting_seconds'   => 7,
        'cooldown_seconds'  => 3,
        'growth_rate'       => 0.06,
        'house_edge'        => 0.03,
        'min_bet'           => 10.0,
        'max_bet'           => 10000.0,
        'min_cashout'       => 1.01,
        'max_multiplier'    => 1000.0,
        'crash_cap'         => 100.0,
        'history_size'      => 30,
        'tick_ms'           => 100,
        'auto_settle'       => true,
        'chat_enabled'      => true,
        'engine_enabled'    => true,
    ],

    'security' => [
        'password_algo'      => PASSWORD_BCRYPT,
        'password_cost'      => 12,
        'max_login_attempts' => 5,
        'lockout_minutes'    => 15,
        'cors_origins'       => ['*'],
        'rate_limit'         => [
            'window' => 60,
            'max'    => 120,
        ],
    ],

    'cron' => [
        'engine_interval_ms' => 500,
        'lock_ttl_seconds'   => 10,
        'keepalive_url'      => getenv('KEEPALIVE_URL') ?: '',
    ],

    'ws' => [
        'host' => getenv('WS_HOST') ?: '0.0.0.0',
        // STOMP gateway (chat / init) — ws/server.php
        'port' => (int)(getenv('WS_PORT') ?: 8090),
        // SFS2X gateway (game rounds / bets) — ws/sfs_server.php
        // Kept separate so both gateways can run side by side.
        'sfs_port' => (int)(getenv('WS_SFS_PORT') ?: 9933),
        'path' => '/BlueBox/websocket',
    ],

    'logging' => [
        'path'  => __DIR__ . '/../storage/logs',
        'level' => getenv('LOG_LEVEL') ?: 'info',
    ],
];
