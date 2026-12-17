<?php
declare(strict_types=1);

namespace App;

final class AdminAudit
{
    private static ?int $requestId = null;

    public static function setup(): void
    {
        Db::run("CREATE TABLE IF NOT EXISTS admin_audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            actor VARCHAR(64) NOT NULL, action VARCHAR(160) NOT NULL,
            details TEXT NOT NULL, outcome VARCHAR(16) NOT NULL DEFAULT 'submitted',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            INDEX audit_date (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function start(string $action): void
    {
        self::setup();
        $details = [];
        foreach (['id', 'amount', 'currency', 'mode', 'reason', 'note', 'reference', 'category', 'username','autoPayoutEnabled','autoPayoutLimit','gateway'] as $key) {
            $value = $_POST[$key] ?? null;
            if (is_string($value)) $details[$key] = mb_substr($value, 0, 255);
        }
        Db::run('INSERT INTO admin_audit_log (actor,action,details) VALUES (?,?,?)',
            [AdminAuth::actor(), $action, json_encode($details, JSON_UNESCAPED_UNICODE)]);
        self::$requestId = Db::lastId();
    }

    public static function finish(bool $success): void
    {
        if (self::$requestId === null) return;
        Db::run("UPDATE admin_audit_log SET outcome=?,completed_at=NOW() WHERE id=? AND outcome='submitted'",
            [$success ? 'succeeded' : 'rejected', self::$requestId]);
    }
}
