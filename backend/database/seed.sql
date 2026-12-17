-- =====================================================================
--  AVAAITOR — Seed data (safe to re-run)
-- =====================================================================

SET NAMES utf8mb4;

-- Engine state singleton
INSERT INTO `engine_state` (`id`, `phase`, `multiplier`)
VALUES (1, 'idle', 1.00)
ON DUPLICATE KEY UPDATE `id` = `id`;

-- Runtime settings
INSERT INTO `settings` (`key`, `value`) VALUES
  ('betting_seconds',        '7'),
  ('round_cooldown_seconds', '3'),
  ('min_bet',                '10'),
  ('max_bet',                '10000'),
  ('max_auto_cashout',       '100'),
  ('house_edge',             '0.03'),
  ('growth_rate',            '0.06'),
  ('crash_cap',              '100'),
  ('engine_enabled',         '1'),
  ('chat_enabled',           '1'),
  ('maintenance',            '0'),
  ('currency',               'BDT'),
  ('currency_symbol',        '৳'),
  ('currency_precision',     '2'),
  ('min_cashout',            '1.01'),
  ('max_multiplier',         '1000'),
  ('history_size',           '30')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);

-- Demo admin (password: Admin@12345) — CHANGE IN PRODUCTION
INSERT INTO `users`
  (`username`, `email`, `password_hash`, `display_name`, `currency`, `role`, `status`, `operator_code`)
VALUES
  ('admin', 'admin@avaaitor.local',
   '$2y$12$lm3/k5GJoDircWRvYGFdPeQTQ16ViLEH0yZI4QRO/0SiQEBr2CP0i',
   'Administrator', 'BDT', 'admin', 'active', 'AVAAITOR')
ON DUPLICATE KEY UPDATE `username` = `username`;

-- Demo player (password: Player@12345) — CHANGE IN PRODUCTION
INSERT INTO `users`
  (`username`, `email`, `password_hash`, `display_name`, `currency`, `role`, `status`, `operator_code`)
VALUES
  ('player1', 'player1@avaaitor.local',
   '$2y$12$rsbRklg.zcIwnRv70l3iGev/PpxIbDDeVTfsR8XpjtKkvqbXf5oL6',
   'Player One', 'BDT', 'player', 'active', 'AVAAITOR')
ON DUPLICATE KEY UPDATE `username` = `username`;

-- Wallets for seeded users
INSERT INTO `wallets` (`user_id`, `currency`, `balance`)
SELECT `id`, `currency`, 10000.00 FROM `users`
WHERE `username` IN ('admin','player1')
ON DUPLICATE KEY UPDATE `balance` = `balance`;
