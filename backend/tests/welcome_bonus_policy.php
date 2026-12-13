<?php
declare(strict_types=1);
namespace App;
final class Economy {
    public static int $amount = 20;
    public static array $credits = [];
    public static function config(): array { return ['startCoins' => self::$amount]; }
    public static function move(int $id, int $coins, string $reason): void { self::$credits[] = [$id, $coins]; }
}
final class RateLimit {
    public static string $address = '192.0.2.1';
    public static function ip(): string { return self::$address; }
}
final class Db {
    public static array $claims = [];
    public static function one(string $sql, array $params = []): ?array {
        if (str_contains($sql, 'wallet_tx')) return null;
        if (str_contains($sql, 'COUNT(*)')) {
            return ['n' => count(array_filter(self::$claims, static fn ($claim) => $claim[3] === $params[0]))];
        }
        return ['ip_hash' => 'test'];
    }
    public static function run(string $sql, array $params = []): object {
        $inserted = 1;
        if (str_contains($sql, 'INSERT IGNORE INTO welcome_bonus_claims')) {
            foreach (self::$claims as $claim) {
                if ($claim[0] === $params[0] || $claim[1] === $params[1] || $claim[2] === $params[2]) $inserted = 0;
            }
            if ($inserted) self::$claims[] = $params;
        }
        return new class($inserted) {
            public function __construct(private int $count) {}
            public function rowCount(): int { return $this->count; }
        };
    }
}
require dirname(__DIR__) . '/src/WelcomeBonus.php';
function check(bool $value, string $name): void {
    if (!$value) throw new \RuntimeException($name);
    echo "PASS $name\n";
}
$device = 'android:' . str_repeat('a', 64);
WelcomeBonus::award(1, 'phone1', $device);
check(Economy::$credits === [[1, 20]], 'First device receives configured amount');
RateLimit::$address = '198.51.100.2';
WelcomeBonus::award(2, 'phone2', $device);
check(count(Economy::$credits) === 1, 'Changed IP does not reset an existing device claim');
WelcomeBonus::award(3, 'phone1', 'android:' . str_repeat('b', 64));
check(count(Economy::$credits) === 1, 'Phone cannot receive a second grant');
WelcomeBonus::award(1, 'phone3', 'android:' . str_repeat('c', 64));
check(count(Economy::$credits) === 1, 'Account cannot receive a second grant');
WelcomeBonus::award(4, 'phone4', 'browser:' . str_repeat('d', 64));
check(count(Economy::$credits) === 1, 'Browser signup cannot issue a separate grant');
Economy::$amount = 0;
WelcomeBonus::award(4, 'phone4', 'android:' . str_repeat('d', 64));
check(count(Economy::$credits) === 1, 'Zero disables grants');
Economy::$amount = 100;
WelcomeBonus::award(4, 'phone4', 'android:' . str_repeat('d', 64));
check(Economy::$credits[1] === [4, 100], 'Updated amount applies to next eligible claim');
echo "Policy unit tests only. Client authenticity and real database concurrency require separate verification.\n";
