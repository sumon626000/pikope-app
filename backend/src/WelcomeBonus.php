<?php
declare(strict_types=1);

namespace App;

/** Server-side welcome grant ledger. Client IDs are a deterrent, not attestation. */
final class WelcomeBonus
{
    public static function setup(): void
    {
        Db::run('CREATE TABLE IF NOT EXISTS welcome_bonus_claims (
            device_hash CHAR(64) PRIMARY KEY,
            phone_hash CHAR(64) NOT NULL UNIQUE,
            user_id BIGINT UNSIGNED NOT NULL UNIQUE,
            ip_hash CHAR(64) NOT NULL,
            coins INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX ip_created (ip_hash, created_at)
        ) ENGINE=InnoDB');
        Db::run('CREATE TABLE IF NOT EXISTS welcome_bonus_eligible (user_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        Db::run('CREATE TABLE IF NOT EXISTS welcome_bonus_ip_locks (
            ip_hash CHAR(64) PRIMARY KEY
        ) ENGINE=InnoDB');
    }

    public static function eligible(int $id): void
    {
        Db::run('INSERT IGNORE INTO welcome_bonus_eligible (user_id) VALUES (?)', [$id]);
    }

    public static function claim(array $user, string $device): array
    {
        if (!empty($user['is_guest'])) throw ApiError::badRequest('Sign in to claim the joining bonus.');
        self::setup();
        Economy::ensureRedeemableColumn();
        return Db::transaction(static function () use ($user, $device): array {
            $locked = Db::one('SELECT * FROM users WHERE id=? FOR UPDATE', [(int) $user['id']]);
            if (Db::one('SELECT user_id FROM welcome_bonus_eligible WHERE user_id=?', [(int) $user['id']])) {
                self::award((int) $user['id'], (string) $locked['phone'], $device);
            }
            return ['user' => Auth::publicUser(Db::one('SELECT * FROM users WHERE id=?', [(int) $user['id']]))];
        });
    }

    /** Called inside the account transaction, after setup has completed. */
    public static function award(int $id, string $phone, string $device): void
    {
        $coins = (int) Economy::config()['startCoins'];
        if ($coins <= 0 || preg_match('/^(android|browser):[a-f0-9]{64}$/D', $device) !== 1) return;
        // Browser storage is resettable. Require Android for cash-equivalent grants.
        if (!str_starts_with($device, 'android:')) return;
        if (Db::one("SELECT id FROM wallet_tx WHERE user_id=? AND reason='welcome' LIMIT 1", [$id])) return;
        $ip = hash('sha256', RateLimit::ip());
        Db::run('INSERT IGNORE INTO welcome_bonus_ip_locks (ip_hash) VALUES (?)', [$ip]);
        Db::one('SELECT ip_hash FROM welcome_bonus_ip_locks WHERE ip_hash=? FOR UPDATE', [$ip]);
        $recent = Db::one('SELECT COUNT(*) AS n FROM welcome_bonus_claims WHERE ip_hash=? AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)', [$ip]);
        // Shared networks can register normally after the grant cap is reached.
        if ((int) $recent['n'] >= 3) return;
        $claim = Db::run('INSERT IGNORE INTO welcome_bonus_claims (device_hash,phone_hash,user_id,ip_hash,coins) VALUES (?,?,?,?,?)',
            [hash('sha256', $device), hash('sha256', $phone), $id, $ip, $coins]);
        if ($claim->rowCount() === 1) Economy::move($id, $coins, 'welcome');
    }
}
