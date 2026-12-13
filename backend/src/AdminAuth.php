<?php
declare(strict_types=1);

namespace App;

/** Admin sign-in: .env ADMIN_USER/PASS, or credentials saved from /admin/account. */
final class AdminAuth
{
    private const KEY = 'admin_auth';
    private const MIN_PASS = 12;
    private static ?string $actor = null;

    public static function isEnabled(): bool
    {
        if (self::stored() !== null) {
            return true;
        }
        $user = trim((string) Config::get('ADMIN_USER', ''));
        $pass = (string) Config::get('ADMIN_PASS', '');
        return $user !== '' && $pass !== '';
    }

    public static function username(): string
    {
        $stored = self::stored();
        if ($stored !== null) {
            return $stored['user'];
        }
        return trim((string) Config::get('ADMIN_USER', ''));
    }

    public static function actor(): string
    {
        return self::$actor ?? self::username();
    }

    public static function isOwner(): bool
    {
        return hash_equals(self::username(), self::actor());
    }

    public static function partners(): array
    {
        $row = Db::one("SELECT v FROM settings WHERE k='admin_partners'");
        return $row === null ? [] : (json_decode($row['v'], true) ?: []);
    }

    public static function savePartner(string $username, string $password, bool $remove = false): void
    {
        if (!self::isOwner()) throw new ApiError(403, 'forbidden', 'Only the owner can manage partner accounts.');
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $username) || $username === self::username()) {
            throw ApiError::badRequest('Choose a distinct partner username with letters, numbers, dot, dash or underscore.');
        }
        if (!$remove && (strlen($password) < 12 || strlen($password) > 128)) {
            throw ApiError::badRequest('Partner password must be 12 to 128 characters.');
        }
        Db::transaction(static function () use ($username, $password, $remove): void {
            Db::run("INSERT IGNORE INTO settings (k,v) VALUES ('admin_partners','{}')");
            $row = Db::one("SELECT v FROM settings WHERE k='admin_partners' FOR UPDATE");
            $partners = json_decode($row['v'], true) ?: [];
            if ($remove) {
                unset($partners[$username]);
            } else {
                if (!isset($partners[$username]) && count($partners) >= 10) throw ApiError::badRequest('Maximum 10 partner accounts.');
                $partners[$username] = ['hash'=>password_hash($password,PASSWORD_DEFAULT),'updatedAt'=>gmdate('c')];
            }
            Db::run("UPDATE settings SET v=? WHERE k='admin_partners'", [json_encode((object) $partners)]);
        });
    }

    public static function verify(string $user, string $pass): bool
    {
        $stored = self::stored();
        $primary = $stored !== null
            ? hash_equals($stored['user'], $user) && password_verify($pass, $stored['passHash'])
            : self::username() !== '' && hash_equals(self::username(), $user) && hash_equals((string) Config::get('ADMIN_PASS', ''), $pass);
        if ($primary) {
            self::$actor = $user;
            return true;
        }
        $partner = self::partners()[$user] ?? null;
        if (is_array($partner) && password_verify($pass, $partner['hash'])) {
            self::$actor = $user;
            return true;
        }
        return false;
    }

    public static function csrfToken(): string
    {
        $user = self::actor();
        $secret = self::csrfSecret();
        return hash_hmac('sha256', 'csrf-v2|' . date('Y-m-d') . '|' . $user, $secret);
    }

    /** @var array{user:string,passHash:string,csrfSecret:string,updatedAt:string}|null|false */
    private static array|null|false $storedCache = false;

    /** @return array{user:string,passHash:string,csrfSecret:string,updatedAt:string}|null */
    public static function stored(): ?array
    {
        if (self::$storedCache !== false) {
            return self::$storedCache;
        }
        $row = Db::one("SELECT v FROM settings WHERE k = ?", [self::KEY]);
        if ($row === null) {
            return self::$storedCache = null;
        }
        $raw = json_decode($row['v'], true);
        if (!is_array($raw) || !is_string($raw['user'] ?? null) || !is_string($raw['passHash'] ?? null)) {
            return self::$storedCache = null;
        }
        $secret = (string) ($raw['csrfSecret'] ?? '');
        if ($secret === '') {
            $secret = hash('sha256', 'csrf|' . $raw['passHash']);
        }
        return self::$storedCache = [
            'user' => $raw['user'],
            'passHash' => $raw['passHash'],
            'csrfSecret' => $secret,
            'updatedAt' => (string) ($raw['updatedAt'] ?? ''),
        ];
    }

    public static function usesStoredCredentials(): bool
    {
        return self::stored() !== null;
    }

    /**
     * @throws ApiError
     */
    public static function change(string $currentPass, string $newUser, string $newPass, ?string $confirm = null): void
    {
        $user = self::username();
        if (!self::verify($user, $currentPass)) {
            throw ApiError::badRequest('Current password is wrong');
        }
        $newUser = trim($newUser);
        if (isset(self::partners()[$newUser])) throw ApiError::badRequest('This username belongs to a partner account.');
        if ($newUser === '' || strlen($newUser) > 64 || !preg_match('/^[A-Za-z0-9._-]+$/', $newUser)) {
            throw ApiError::badRequest('Username must be 1–64 letters, numbers, dots, underscores or hyphens');
        }
        if (strlen($newPass) < self::MIN_PASS) {
            throw ApiError::badRequest('New password must be at least ' . self::MIN_PASS . ' characters');
        }
        if ($confirm !== null && !hash_equals($newPass, $confirm)) {
            throw ApiError::badRequest('New password and confirmation do not match');
        }
        $payload = [
            'user' => $newUser,
            'passHash' => password_hash($newPass, PASSWORD_DEFAULT),
            'csrfSecret' => bin2hex(random_bytes(32)),
            'updatedAt' => gmdate('c'),
        ];
        Db::run(
            "INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            [self::KEY, json_encode($payload)]
        );
        self::$storedCache = false;
    }

    private static function csrfSecret(): string
    {
        $stored = self::stored();
        if ($stored !== null) {
            return $stored['csrfSecret'];
        }
        $user = trim((string) Config::get('ADMIN_USER', ''));
        $pass = (string) Config::get('ADMIN_PASS', '');
        return hash('sha256', 'env-admin-csrf|' . $user . '|' . $pass);
    }
}
