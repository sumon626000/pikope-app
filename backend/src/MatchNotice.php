<?php
declare(strict_types=1);

namespace App;

final class MatchNotice
{
    private static function setup(): void
    {
        static $ready = false;
        if ($ready) return;
        Db::run('CREATE TABLE IF NOT EXISTS match_notice (
            id TINYINT PRIMARY KEY, title VARCHAR(80) NOT NULL,
            body VARCHAR(500) NOT NULL, image MEDIUMBLOB NULL, preview_user_id BIGINT UNSIGNED NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        Db::run('CREATE TABLE IF NOT EXISTS match_notice_library (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(80) NOT NULL, body VARCHAR(500) NOT NULL,
            image MEDIUMBLOB NULL, preview_user_id BIGINT UNSIGNED NULL, active TINYINT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        Db::run('CREATE TABLE IF NOT EXISTS match_notice_views (
            day DATE NOT NULL, user_id BIGINT UNSIGNED NOT NULL, slot TINYINT NOT NULL,
            PRIMARY KEY (day, user_id, slot)
        ) ENGINE=InnoDB');
        $ready = true;
    }

    public static function current(): ?array
    {
        self::setup();
        return Db::one('SELECT title, body, image, preview_user_id FROM match_notice WHERE id = 1');
    }

    public static function entries(): array
    {
        self::setup();
        return Db::all('SELECT * FROM match_notice_library ORDER BY id DESC LIMIT 100');
    }

    public static function entry(int $id): ?array
    {
        self::setup();
        return Db::one('SELECT * FROM match_notice_library WHERE id = ?', [$id]);
    }

    public static function save(int $id, string $title, string $body, ?string $image, ?int $preview): void
    {
        self::setup();
        if ($id > 0) {
            Db::run('UPDATE match_notice_library SET title=?,body=?,image=COALESCE(?,image),preview_user_id=? WHERE id=?',
                [$title, $body, $image, $preview, $id]);
            $entry = self::entry($id);
            if (!empty($entry['active'])) self::activate($id);
        } else {
            Db::run('INSERT INTO match_notice_library (title,body,image,preview_user_id) VALUES (?,?,?,?)',
                [$title, $body, $image, $preview]);
        }
    }

    public static function activate(int $id): void
    {
        $entry = self::entry($id);
        if ($entry === null) throw new \InvalidArgumentException('Banner not found.');
        Db::transaction(static function () use ($id, $entry): void {
        Db::run('UPDATE match_notice_library SET active = 0');
        Db::run('UPDATE match_notice_library SET active = 1 WHERE id=?', [$id]);
        self::publish($entry['title'], $entry['body'], $entry['image'], $entry['preview_user_id'] === null ? null : (int) $entry['preview_user_id']);
        });
    }

    public static function delete(int $id): void
    {
        self::setup();
        Db::transaction(static function () use ($id): void {
            $entry = self::entry($id);
            if (!empty($entry['active'])) self::stop();
            Db::run('DELETE FROM match_notice_library WHERE id=?', [$id]);
        });
    }

    public static function publish(string $title, string $body, ?string $image, ?int $previewUserId): void
    {
        self::setup();
        Db::run('INSERT INTO match_notice (id,title,body,image,preview_user_id) VALUES (1,?,?,?,?)
            ON DUPLICATE KEY UPDATE title=VALUES(title),body=VALUES(body),image=VALUES(image),preview_user_id=VALUES(preview_user_id)',
            [$title, $body, $image, $previewUserId]);
        Db::run('DELETE FROM match_notice_views WHERE day < ?', [
            (new \DateTimeImmutable('today', new \DateTimeZone('Asia/Dhaka')))->format('Y-m-d'),
        ]);
    }

    public static function stop(): void
    {
        self::setup();
        Db::run('DELETE FROM match_notice WHERE id = 1');
        Db::run('UPDATE match_notice_library SET active = 0');
    }

    public static function claim(array $user): array
    {
        if (!empty($user['is_guest'])) return ['notice' => null];
        $notice = self::current();
        if ($notice === null || ($notice['preview_user_id'] !== null && (int) $notice['preview_user_id'] !== (int) $user['id'])) {
            return ['notice' => null];
        }
        unset($notice['preview_user_id']);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka'));
        $minute = (int) $now->format('G') * 60 + (int) $now->format('i');
        $claimed = Db::run('INSERT IGNORE INTO match_notice_views (day,user_id,slot) VALUES (?,?,?)',
            [$now->format('Y-m-d'), (int) $user['id'], intdiv($minute, 288)]);
        if ($claimed->rowCount() !== 1) return ['notice' => null];
        $notice['image'] = $notice['image'] === null ? null : base64_encode($notice['image']);
        return ['notice' => $notice];
    }

    public static function compress(array $upload): ?string
    {
        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) return null;
        $file = (string) ($upload['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file) || filesize($file) > 8 * 1024 * 1024) {
            throw new \InvalidArgumentException('Upload a JPG, PNG or WebP under 8 MB.');
        }
        $info = @getimagesize($file);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] * $info[1] > 16000000) {
            throw new \InvalidArgumentException('Use JPG, PNG or WebP up to 16 megapixels.');
        }
        if (!function_exists('imagewebp') || !(gd_info()['WebP Support'] ?? false)) {
            throw new \InvalidArgumentException('Enable PHP GD with WebP support to upload images.');
        }
        $source = @imagecreatefromstring(file_get_contents($file));
        if (!$source) throw new \InvalidArgumentException('The image could not be opened.');
        foreach ([1280, 960, 720] as $limit) {
            $scale = min(1, $limit / max($info[0], $info[1]));
            $width = max(1, (int) round($info[0] * $scale));
            $height = max(1, (int) round($info[1] * $scale));
            $image = imagecreatetruecolor($width, $height);
            imagealphablending($image, false);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagesavealpha($image, true);
            imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
            foreach ([84, 76, 68] as $quality) {
                ob_start();
                $ok = imagewebp($image, null, $quality);
                $bytes = ob_get_clean();
                if ($ok && strlen($bytes) > 0 && strlen($bytes) <= 400 * 1024) return $bytes;
            }
        }
        throw new \InvalidArgumentException('Image could not be compressed under 400 KB.');
    }
}
