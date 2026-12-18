<?php
declare(strict_types=1);

namespace App;

/** Routes and the account / profile / leaderboard handlers. */
final class Api
{
    private const AVATAR_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const AVATAR_MAX_BYTES = 2 * 1024 * 1024;
    private const BOT_WIN_XP = 10;
    private const BOT_PLAY_XP = 4;

    public static function handle(): never
    {
        if (Http::method()==='POST' && in_array(Http::path(),['/webhooks/payme','/webhooks/payme/demo'],true)) {
            try {
                $raw=file_get_contents('php://input') ?: '';
                if(strlen($raw)>65536)throw ApiError::badRequest('Callback too large.');
                $body=json_decode($raw,true);
                if(!is_array($body))throw ApiError::badRequest('Invalid callback.');
                if(Http::path()==='/webhooks/payme/demo')Payme::demoWebhook($body);
                else Payme::webhook($body);
                header('Content-Type: text/plain; charset=utf-8');exit('success');
            }catch(ApiError $e){Http::json(['error'=>$e->errorCode],$e->status);}
            catch(\Throwable){Http::json(['error'=>'verification_unavailable'],503);}
        }
        if (Http::method() === 'GET' && Http::path() === '/deposit/chaopaopay/return') ChaoPaoPay::returnHtml();
        if (Http::method() === 'POST' && in_array(Http::path(),['/webhooks/chaopaopay','/webhooks/chaopaopay/payout'],true)) {
            try {
                $raw = file_get_contents('php://input') ?: '';
                if (strlen($raw)>65536) throw ApiError::badRequest('Callback too large.');
                $body = json_decode($raw,true);
                if (!is_array($body)) throw ApiError::badRequest('Invalid callback.');
                Http::json(Http::path()==='/webhooks/chaopaopay/payout' || ($body['type']??'')==='payout'
                    ? ChaoPaoPayout::webhook($body) : ChaoPaoPay::webhook($body));
            } catch (ApiError $e) {
                Http::json(['success'=>false,'error'=>$e->errorCode],$e->status);
            } catch (\Throwable) {
                Http::json(['success'=>false,'error'=>'verification_unavailable'],503);
            }
        }
        if (Http::method() === 'GET' && Http::path() === '/deposit/zinipay/return') {
            ZiniPay::returnHtml();
        }
        if (Http::method() === 'GET' && Http::path() === '/deposit/nowpayments/return') {
            NowPayments::returnHtml();
        }
        if (Http::method() === 'POST' && Http::path() === '/webhooks/zinipay') {
            $raw = file_get_contents('php://input') ?: '';
            $body = json_decode($raw, true);
            Http::json(ZiniPay::webhook(is_array($body) ? $body : []));
        }
        if (Http::method() === 'POST' && Http::path() === '/webhooks/nowpayments') {
            $raw = file_get_contents('php://input') ?: '';
            $body = json_decode($raw, true);
            Http::json(NowPayments::webhook(is_array($body) ? $body : []));
        }
        Cors::apply();
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        if (Http::method() === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
        try {
            if (str_starts_with(Http::path(), '/admin')) {
                Admin::handle(Http::method(), Http::path());
            }
            Http::json(self::route(Http::method(), Http::path()));
        } catch (ApiError $e) {
            Http::json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            error_log('[api] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            Http::json([
                'error' => 'server_error',
                'message' => Config::debug() ? $e->getMessage() : 'Something went wrong',
            ], 500);
        }
    }

    private static function route(string $method, string $path): array
    {
        $m = [];
        return match (true) {
            $method === 'GET' && $path === '/health' => [
                'ok' => true,
                'time' => GameService::nowMs(),
                // Deploy fingerprint — bump when verifying Hostinger sync.
                'build' => '2026-11-17-pay-routes-v2',
                'routes' => [
                    'zinipayReturn' => true,
                    'nowpaymentsReturn' => true,
                ],
            ],
            // Where the app finds the WebSocket server; null means it polls instead.
            $method === 'GET' && $path === '/app/update' => AppUpdate::published(),
            $method === 'GET' && $path === '/landing/public' => self::landingPublic(),
            $method === 'GET' && $path === '/config' => [
                'ws' => Config::get('WS_PUBLIC_URL') ?: null,
                'facebook' => SupportLinks::config()['facebook'],
                'telegram' => SupportLinks::config()['telegram'],
            ],

            $method === 'POST' && $path === '/auth/guest' => self::guest(),
            $method === 'POST' && $path === '/auth/register' => self::register(),
            $method === 'POST' && $path === '/auth/login' => self::login(),
            $method === 'POST' && $path === '/auth/logout' => self::logout(),
            $method === 'POST' && $path === '/auth/forgot' => self::forgot(),
            $method === 'POST' && $path === '/auth/reset' => self::resetPassword(),

            $method === 'POST' && $path === '/bonus/claim' => WelcomeBonus::claim(Auth::user(), Http::str('bonusDeviceKey', 80, false)),
            $method === 'GET' && $path === '/me' => ['user' => Auth::publicUser(Auth::user())],
            $method === 'PATCH' && $path === '/me' => self::updateMe(),
            $method === 'POST' && $path === '/me/avatar' => self::uploadAvatar(),
            $method === 'GET' && $path === '/me/active' => ['match' => GameService::activeFor((int) Auth::user()['id'])],

            // 1v1 challenges between online players.
            $method === 'GET' && $path === '/challenge/online' => ['players' => ChallengeService::online(Auth::user())],
            $method === 'POST' && $path === '/challenge/send' => ChallengeService::send(
                Auth::user(), self::int(Http::body(), 'toUserId'), Http::str('game', 16),
                is_int(Http::body()['level'] ?? null) ? Http::body()['level'] : null
            ),
            $method === 'GET' && $path === '/challenge/inbox' => ChallengeService::inbox(Auth::user()),
            $method === 'POST' && preg_match('#^/challenge/(\\d+)/accept$#', $path, $m) === 1 => self::throttled('rooms', 60, 300, static fn (): array => ChallengeService::accept(Auth::user(), (int) $m[1])),
            $method === 'POST' && preg_match('#^/challenge/(\\d+)/decline$#', $path, $m) === 1 => ChallengeService::decline(Auth::user(), (int) $m[1]),
            $method === 'POST' && preg_match('#^/challenge/(\\d+)/cancel$#', $path, $m) === 1 => ChallengeService::cancel(Auth::user(), (int) $m[1]),

            // Lobby: wallet, bet levels, daily bonus, cue shop - in one call.
            $method === 'GET' && $path === '/lobby' => Economy::lobby(Auth::user()),
            $method === 'POST' && $path === '/daily/claim' => self::throttled('daily', 10, 60, self::claimDaily(...)),
            $method === 'POST' && $path === '/shop/coins/buy' => self::throttled('coin_shop', 30, 3600, self::buyCoinPack(...)),
            $method === 'POST' && $path === '/cues/buy' => self::cue(true),
            $method === 'POST' && $path === '/me/cue' => self::cue(false),
            $method === 'POST' && $path === '/boards/select' => self::selectBoard(),
            $method === 'GET' && $path === '/me/history' => self::history(),
            $method === 'GET' && $path === '/me/stats' => self::matchStats(),
            $method === 'GET' && $path === '/me/activity' => self::activity(),
            $method === 'GET' && $path === '/me/redeems' => self::redeems(),
            $method === 'POST' && $path === '/redeem/request' => self::throttled('redeem', 10, 3600, self::redeemRequest(...)),
            $method === 'POST' && $path === '/redeem/cancel' => self::throttled('redeem', 20, 3600, self::redeemCancel(...)),
            $method === 'GET' && $path === '/transfer/lookup' => self::transferLookup(),
            $method === 'GET' && $path === '/transfer/history' => self::transferHistory(),
            $method === 'POST' && $path === '/transfer/send' => self::throttled('transfer', 15, 3600, static function (): array {
                RateLimit::hit('transfer-burst:' . Auth::user()['id'], 2, 15);
                return self::transferSend();
            }),
            $method === 'POST' && $path === '/deposit/request' => self::throttled('deposit', 15, 3600, self::depositRequest(...)),
            $method === 'POST' && $path === '/deposit/zinipay/start' => self::throttled('zini', 20, 3600, self::ziniPayStart(...)),
            $method === 'POST' && $path === '/deposit/chaopaopay/start' => self::throttled('chaopao',20,3600,self::chaoPaoStart(...)),
            $method === 'POST' && $path === '/deposit/chaopaopay/finish' => self::throttled('chaopao-check',40,3600,self::chaoPaoFinish(...)),
            $method === 'POST' && $path === '/deposit/zinipay/finish' => self::throttled('zini', 40, 3600, self::ziniPayFinish(...)),
            $method === 'POST' && $path === '/deposit/nowpayments/start' => self::throttled('nowpay', 20, 3600, self::nowPaymentsStart(...)),
            $method === 'POST' && $path === '/deposit/nowpayments/finish' => self::throttled('nowpay', 40, 3600, self::nowPaymentsFinish(...)),
            $method === 'POST' && $path === '/match-notice/claim' => MatchNotice::claim(Auth::user()),
            $method === 'GET' && $path === '/notices' => self::notices(),
            $method === 'GET' && $path === '/me/notifications' => self::notifications(),
            $method === 'POST' && $path === '/me/notifications/read' => self::readNotifications(),
            $method === 'POST' && $path === '/me/push-token' => self::pushToken(),
            $method === 'POST' && $path === '/me/push-token/remove' => self::removePushToken(),
            $method === 'GET' && $path === '/referral' => self::referral(),
            $method === 'POST' && $path === '/referral/apply' => self::applyReferral(),

            $method === 'GET' && $path === '/leaderboard' => self::leaderboard(),
            $method === 'POST' && $path === '/matches/bot' => self::throttled('bot', 30, 3600, self::botMatch(...)),

            $method === 'POST' && $path === '/rooms' => self::throttled('rooms', 60, 300, static fn (): array => RoomService::create(
                Auth::user(),
                Http::str('game', 16),
                (bool) (Http::body()['private'] ?? false),
                is_int(Http::body()['level'] ?? null) ? Http::body()['level'] : null
            )),
            $method === 'POST' && $path === '/rooms/quick' => self::throttled('rooms', 60, 300, static fn (): array => RoomService::quick(
                Auth::user(), Http::str('game', 16), is_int(Http::body()['level'] ?? null) ? Http::body()['level'] : null
            )),
            $method === 'POST' && $path === '/rooms/join' => self::throttled('rooms', 60, 300, static fn (): array => RoomService::join(Auth::user(), Http::str('code', 6))),
            $method === 'GET' && preg_match('#^/rooms/(\d+)$#', $path, $m) === 1 => RoomService::get((int) $m[1], Auth::user()),
            $method === 'POST' && preg_match('#^/rooms/(\d+)/leave$#', $path, $m) === 1 => RoomService::leave((int) $m[1], Auth::user()),
            $method === 'POST' && preg_match('#^/rooms/(\d+)/rematch$#', $path, $m) === 1 => RoomService::rematch((int) $m[1], Auth::user()),

            $method === 'GET' && preg_match('#^/games/(\d+)/chat$#', $path, $m) === 1 => ['chat' => GameService::chat(
                (int) $m[1], (int) Auth::user()['id'], null, (int) ($_GET['after'] ?? 0)
            )],
            $method === 'POST' && preg_match('#^/games/(\d+)/chat$#', $path, $m) === 1 => self::throttled('chat', 20, 10, static fn (): array => GameService::chat(
                (int) $m[1], (int) Auth::user()['id'], Http::body()
            )),
            $method === 'GET' && preg_match('#^/games/(\d+)$#', $path, $m) === 1 => GameService::get(
                (int) $m[1], (int) Auth::user()['id'], (int) ($_GET['since'] ?? 0)
            ),
            $method === 'POST' && preg_match('#^/games/(\d+)/actions$#', $path, $m) === 1 => self::gameAct(
                (int) $m[1], (int) Auth::user()['id'], Http::body()
            ),
            $method === 'POST' && preg_match('#^/games/(\d+)/aim$#', $path, $m) === 1 => self::throttled('aim', 80, 10, static fn (): array => GameService::shareAim(
                (int) $m[1], (int) Auth::user()['id'], Http::body()
            )),

            default => throw ApiError::notFound('No such endpoint'),
        };
    }

    // --------------------------------------------------------------- auth

    /**
     * Runs [$fn] unless this player has hit [$bucket] more than [$limit]
     * times in [$windowSeconds]: a cheap brake on scripted abuse of the
     * endpoints that move coins or create rooms.
     * @param callable(): array<string,mixed> $fn
     * @return array<string,mixed>
     */
    private static function throttled(string $bucket, int $limit, int $windowSeconds, callable $fn): array
    {
        RateLimit::hit($bucket . ':' . Auth::user()['id'], $limit, $windowSeconds);
        return $fn();
    }

    private static function session(int $userId): array
    {
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$userId]);
        return ['token' => Auth::issueToken($userId), 'user' => Auth::publicUser($user)];
    }

    /** An anonymous account, so playing online needs no sign-up. */
    private static function guest(): array
    {
        // Mobile networks put many players behind one address.
        RateLimit::hit('guest:' . RateLimit::ip(), 40, 3600);
        $name = Auth::randomDisplayName();
        $avatar = self::cleanAvatar(Http::str('avatar', 255, false)) ?? 'asset:avatar_1';
        Db::run('INSERT INTO users (display_name, avatar, is_guest, name_set, coins) VALUES (?, ?, 1, 1, 0)', [$name, $avatar]);
        $id = Db::lastId();

        return self::session($id);
    }

    /** New account, or - with a guest's token - that guest account gains a login. */
    private static function register(): array
    {
        RateLimit::hit('register:' . RateLimit::ip(), 20, 3600);
        $phone = Phone::normalize(Http::str('phone', 20));
        $password = Http::str('password', 200);
        if (strlen($password) < 6) {
            throw ApiError::badRequest('Password must be at least 6 characters', 'weak_password');
        }
        if (Db::one('SELECT id FROM users WHERE phone = ?', [$phone]) !== null) {
            throw ApiError::conflict('An account with this mobile number already exists. Please log in.', 'phone_taken');
        }
        WelcomeBonus::setup();
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (Http::bearer() !== null) {
            $guest = Auth::user();
            if (!$guest['is_guest']) {
                throw ApiError::conflict('This account already has a login', 'not_guest');
            }
            Db::run('UPDATE users SET phone = ?, password_hash = ?, is_guest = 0, email = NULL WHERE id = ?', [$phone, $hash, $guest['id']]);
            WelcomeBonus::eligible((int) $guest['id']);
            Auth::attachReferral((int) $guest['id'], Http::str('referralCode', 8, false), true);
            return ['token' => Http::bearer(), 'user' => Auth::publicUser(Db::one('SELECT * FROM users WHERE id = ?', [$guest['id']]))];
        }
        $name = Auth::randomDisplayName();
        Auth::assertReferralAvailable(Http::str('referralCode', 8, false));
        Db::run('INSERT INTO users (phone, password_hash, display_name, is_guest, name_set, coins) VALUES (?, ?, ?, 0, 1, 0)', [$phone, $hash, $name]);
        $id = Db::lastId();

        WelcomeBonus::eligible($id);
        Auth::attachReferral($id, Http::str('referralCode', 8, false));
        return self::session($id);
    }

    private static function login(): array
    {
        $phone = Phone::normalize(Http::str('phone', 20));
        $password = Http::str('password', 200);
        $ip = RateLimit::ip();
        $recent = (int) Db::one(
            'SELECT COUNT(*) AS n FROM login_attempts WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)',
            [$phone]
        )['n'];
        if ($recent >= 5) {
            throw new ApiError(429, 'too_many_attempts', 'Too many attempts. Try again in 15 minutes.');
        }
        $user = Db::one('SELECT * FROM users WHERE phone = ?', [$phone]);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            Db::run('INSERT INTO login_attempts (email, ip) VALUES (?, ?)', [$phone, $ip]);
            if ($user === null) {
                throw new ApiError(401, 'account_not_found', 'No account found with this mobile number. Please sign up.');
            }
            throw new ApiError(401, 'bad_credentials', 'Wrong mobile number or password');
        }
        Db::run('DELETE FROM login_attempts WHERE email = ?', [$phone]);
        return self::session((int) $user['id']);
    }

    /** Forgot-password SMS OTP only (sign-up has no OTP). Same reply whether the number exists. */
    private static function forgot(): array
    {
        $otpCfg = OtpSms::config();
        if (!$otpCfg['enabled']) {
            throw ApiError::badRequest('Password reset by SMS is turned off. Contact support.', 'forgot_disabled');
        }
        $phone = Phone::normalize(Http::str('phone', 20));
        RateLimit::hit('forgot-ip:' . RateLimit::ip(), (int) $otpCfg['maxPerIpPerHour'], 3600);
        RateLimit::hit('forgot:' . $phone, (int) $otpCfg['maxPerPhonePerHour'], 3600);
        $user = Db::one('SELECT id FROM users WHERE phone = ? AND banned = 0', [$phone]);
        if ($user !== null) {
            try {
                Db::transaction(static function () use ($user, $phone, $otpCfg): void {
                    $code = OtpSms::generateCode();
                    $mins = (int) $otpCfg['validMinutes'];
                    Db::run('DELETE FROM password_resets WHERE user_id = ?', [$user['id']]);
                    Db::run(
                        "INSERT INTO password_resets (user_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL $mins MINUTE))",
                        [$user['id'], hash('sha256', $user['id'] . ':' . $code)]
                    );
                    Sms::sendOtp($phone, $code);
                });
            } catch (ApiError) {
                // Rollback removes the reset row; same response whether the number exists.
            }
        }
        return ['ok' => true];
    }

    private static function resetPassword(): array
    {
        $digits = (int) OtpSms::config()['otpDigits'];
        $phone = Phone::normalize(Http::str('phone', 20));
        $code = Http::str('code', $digits);
        $password = Http::str('password', 200);
        if (strlen($password) < 8) {
            throw ApiError::badRequest('Password must be at least 8 characters', 'weak_password');
        }
        if (strlen($code) !== $digits || preg_match('/^\d+$/', $code) !== 1) {
            throw ApiError::badRequest('Enter the full OTP from SMS', 'bad_code');
        }
        $bad = new ApiError(400, 'bad_code', 'That code is wrong or has expired');
        $user = Db::one('SELECT id FROM users WHERE phone = ?', [$phone]);
        $reset = $user === null ? null
            : Db::one('SELECT * FROM password_resets WHERE user_id = ? AND expires_at > NOW()', [$user['id']]);
        if ($reset === null || $reset['attempts'] >= 5) {
            throw $bad;
        }
        if (!hash_equals($reset['code_hash'], hash('sha256', $user['id'] . ':' . $code))) {
            Db::run('UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?', [$reset['id']]);
            throw $bad;
        }
        Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        Db::run('DELETE FROM password_resets WHERE user_id = ?', [$user['id']]);
        Db::run('DELETE FROM auth_tokens WHERE user_id = ?', [$user['id']]);
        Db::run('DELETE FROM login_attempts WHERE email = ?', [$phone]);
        return self::session((int) $user['id']);
    }

    private static function logout(): array
    {
        $user = Auth::user();
        Db::run('DELETE FROM auth_tokens WHERE id = ?', [$user['token_id']]);
        return ['ok' => true];
    }

    // ------------------------------------------------------------ profile

    /** Only bundled avatars or this server's own uploads are accepted. */
    private static function cleanAvatar(string $avatar): ?string
    {
        if ($avatar === '') {
            return null;
        }
        if (preg_match('/^asset:avatar_[1-9][0-9]?$/', $avatar) === 1) {
            return $avatar;
        }
        $own = 'url:' . Config::get('APP_URL') . '/uploads/avatars/';
        if (str_starts_with($avatar, $own) && preg_match('#^[\w.\-]+$#', substr($avatar, strlen($own))) === 1) {
            return $avatar;
        }
        throw ApiError::badRequest('Unknown avatar', 'bad_avatar');
    }

    private static function updateMe(): array
    {
        $user = Auth::user();
        Auth::ensureNameChangedColumn();
        Auth::ensureChallengesEnabledColumn();
        Auth::ensureChallengeGameColumns();
        $name = Http::str('displayName', 40, false);
        $body = Http::body();
        $challenges = array_key_exists('challengesEnabled', $body) ? (bool) $body['challengesEnabled'] : null;
        $pool = array_key_exists('challengePoolEnabled', $body) ? (bool) $body['challengePoolEnabled'] : null;
        $ludo = array_key_exists('challengeLudoEnabled', $body) ? (bool) $body['challengeLudoEnabled'] : null;
        $carrom = array_key_exists('challengeCarromEnabled', $body) ? (bool) $body['challengeCarromEnabled'] : null;
        $poolVal = $pool ?? (bool) ($user['challenge_pool'] ?? 1);
        $ludoVal = $ludo ?? (bool) ($user['challenge_ludo'] ?? 1);
        $carromVal = $carrom ?? (bool) ($user['challenge_carrom'] ?? 1);
        if ($pool !== null || $ludo !== null || $carrom !== null) {
            $challenges = $poolVal || $ludoVal || $carromVal;
        }
        $avatar = self::cleanAvatar(Http::str('avatar', 255, false));
        $skin = Http::str('tableSkin', 32, false);
        if ($skin !== '' && !Economy::poolBoardAllowed((int) $user['id'], $skin)) {
            throw ApiError::badRequest('Unknown table', 'bad_skin');
        }
        if ($name !== '' && preg_match('/^[A-Za-z0-9_]{3,16}$/', $name) !== 1) {
            throw ApiError::badRequest('Use 3-16 letters, numbers or _ for your nickname', 'bad_name');
        }
        $rename = $name !== '' && $name !== (string) $user['display_name'];
        if ($rename) {
            $allowed = Auth::nameChangeAllowedAt($user);
            if ($allowed !== null) {
                throw ApiError::badRequest('You can change your name again after ' . substr($allowed, 0, 10), 'name_cooldown');
            }
        }
        Db::run(
            'UPDATE users SET display_name = ?, avatar = ?, table_skin = ?, name_set = ?, name_changed_at = ?,
             challenges_enabled = ?, challenge_pool = ?, challenge_ludo = ?, challenge_carrom = ? WHERE id = ?',
            [
                $rename ? $name : $user['display_name'],
                $avatar ?? $user['avatar'],
                $skin === '' ? $user['table_skin'] : $skin,
                $rename ? 1 : $user['name_set'],
                $rename ? date('Y-m-d H:i:s') : ($user['name_changed_at'] ?? null),
                $challenges === null ? (int) ($user['challenges_enabled'] ?? 1) : ($challenges ? 1 : 0),
                $poolVal ? 1 : 0,
                $ludoVal ? 1 : 0,
                $carromVal ? 1 : 0,
                $user['id'],
            ]
        );
        return ['user' => Auth::publicUser(Db::one('SELECT * FROM users WHERE id = ?', [$user['id']]))];
    }

    private static function uploadAvatar(): array
    {
        $user = Auth::user();
        $file = $_FILES['file'] ?? null;
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ApiError::badRequest('No image received', 'no_file');
        }
        if ($file['size'] > self::AVATAR_MAX_BYTES) {
            throw ApiError::badRequest('Image must be under 2 MB', 'file_too_large');
        }
        // Trust the bytes, not the client's file name or content type.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $ext = self::AVATAR_TYPES[$mime] ?? null;
        if ($ext === null || @getimagesize($file['tmp_name']) === false) {
            throw ApiError::badRequest('Use a JPEG, PNG or WebP image', 'bad_image');
        }
        $dir = dirname(__DIR__) . '/public/uploads/avatars';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Upload directory is not writable');
        }
        $name = $user['id'] . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], "$dir/$name")) {
            throw new \RuntimeException('Could not store the upload');
        }
        $prefix = 'url:' . Config::get('APP_URL') . '/uploads/avatars/';
        if (str_starts_with((string) $user['avatar'], $prefix)) {
            @unlink($dir . '/' . basename(substr($user['avatar'], strlen($prefix))));
        }
        Db::run('UPDATE users SET avatar = ? WHERE id = ?', [$prefix . $name, $user['id']]);
        return ['user' => Auth::publicUser(Db::one('SELECT * FROM users WHERE id = ?', [$user['id']]))];
    }

    /** This player's invite code, and what they have earned from it. */
    private static function referral(): array
    {
        $user = Auth::user();
        $public = Auth::publicUser($user);
        return ['code' => $public['referralCode'], 'percent' => (int) Economy::config()['referralPercent'], 'referredBy' => $public['referredBy']]
            + Economy::referralReport((int) $user['id']);
    }

    /** Attach this account to a friend's code. The code is optional at sign-up. */
    private static function applyReferral(): array
    {
        $user = Auth::user();
        $uid = (int) $user['id'];
        RateLimit::hit('referral-apply:' . $uid, 10, 3600);
        RateLimit::hit('referral-apply-ip:' . RateLimit::ip(), 40, 3600);
        Auth::attachReferral($uid, Http::str('code', 12));
        return ['user' => Auth::publicUser(Db::one('SELECT * FROM users WHERE id = ?', [$uid]))];
    }

    // -------------------------------------------------------- leaderboard

    private static function leaderboard(): array
    {
        Auth::user();
        $rows = Db::all(
            'SELECT id, display_name, avatar, wins, games, xp FROM users
             WHERE games > 0 AND is_bot = 0 ORDER BY wins DESC, games DESC, id ASC LIMIT 50'
        );
        return ['entries' => array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'name' => $r['display_name'], 'avatar' => $r['avatar'],
            'wins' => (int) $r['wins'], 'games' => (int) $r['games'],
            'level' => Economy::levelOf((int) $r['xp'])['level'], 'rank' => Economy::rankOf((int) $r['wins'])['name'],
        ], $rows)];
    }

    private static function int(array $body, string $key): int
    {
        $v = $body[$key] ?? null;
        if (!is_int($v)) {
            throw ApiError::badRequest("'$key' must be an integer");
        }
        return $v;
    }

    private static function fresh(int $uid): array
    {
        return Auth::publicUser(Db::one('SELECT * FROM users WHERE id = ?', [$uid]));
    }

    private static function buyCoinPack(): array
    {
        $r = CoinShop::buy(Auth::user(), Http::str('id', 32));
        return ['user' => $r['user'], 'receiveCoins' => $r['receiveCoins']];
    }

    private static function claimDaily(): array
    {
        $user = Auth::user();
        $reward = Economy::claimDaily($user);
        $now = Db::one('SELECT * FROM users WHERE id = ?', [$user['id']]);
        return ['reward' => $reward, 'daily' => Economy::dailyStatus($now), 'user' => Auth::publicUser($now)];
    }

    private static function cue(bool $buy): array
    {
        $user = Auth::user();
        $id = Http::str('id', 32);
        $buy ? Economy::buyCue($user, $id) : Economy::equipCue($user, $id);
        return ['user' => self::fresh((int) $user['id'])];
    }

    /** Buy a board if needed, then keep that one selected. */
    private static function selectBoard(): array
    {
        $user = Auth::user();
        Economy::selectBoard($user, Http::str('kind', 16), Http::str('id', 32));
        return ['user' => self::fresh((int) $user['id'])];
    }

    /** The player's latest matches, newest first. */
    private static function history(): array
    {
        $rows = Db::all(
            'SELECT game, mode, won, coins_delta, stake, prize, UNIX_TIMESTAMP(created_at) AS at FROM match_results
             WHERE user_id = ? ORDER BY id DESC LIMIT 40',
            [Auth::user()['id']]
        );
        return ['matches' => array_map(static fn ($r) => [
            'game' => $r['game'], 'mode' => $r['mode'], 'won' => (bool) $r['won'], 'coins' => (int) $r['coins_delta'],
            'stake' => (int) $r['stake'], 'prize' => (int) $r['prize'], 'at' => (int) $r['at'] * 1000,
        ], $rows)];
    }

    /** Lifetime and today match counts for profile / settings. */
    private static function matchStats(): array
    {
        $uid = (int) Auth::user()['id'];
        $u = Db::one('SELECT wins, games FROM users WHERE id = ?', [$uid]);
        $wins = (int) ($u['wins'] ?? 0);
        $games = (int) ($u['games'] ?? 0);
        $losses = max(0, $games - $wins);
        $today = Db::one(
            'SELECT COUNT(*) AS played, COALESCE(SUM(won), 0) AS wins
             FROM match_results
             WHERE user_id = ? AND created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY',
            [$uid]
        );
        $todayPlayed = (int) ($today['played'] ?? 0);
        $todayWins = (int) ($today['wins'] ?? 0);
        $todayLosses = max(0, $todayPlayed - $todayWins);
        return [
            'totalGames' => $games,
            'totalWins' => $wins,
            'totalLosses' => $losses,
            'winRate' => $games > 0 ? (int) round(100 * $wins / $games) : 0,
            'todayPlayed' => $todayPlayed,
            'todayWins' => $todayWins,
            'todayLosses' => $todayLosses,
        ];
    }

    /** Matches, coin movements, shop buys and redeem requests — newest first. */
    private static function activity(): array
    {
        $limit = (int) ($_GET['limit'] ?? 60);
        return ['items' => Redeem::activityFeed((int) Auth::user()['id'], $limit)];
    }

    private static function redeems(): array
    {
        return ['requests' => Redeem::listForUser((int) Auth::user()['id'])];
    }

    private static function redeemRequest(): array
    {
        $coins = self::int(Http::body(), 'coins');
        $provider = Http::str('walletProvider', 24);
        $wallet = Http::str('walletNumber', 20);
        return Redeem::create((int) Auth::user()['id'], $coins, $provider, $wallet, Http::str('requestKey',80,false));
    }

    private static function redeemCancel(): array
    {
        $id = self::int(Http::body(), 'id');
        return Redeem::cancelByUser((int) Auth::user()['id'], $id);
    }

    private static function transferLookup(): array
    {
        $code = trim((string) ($_GET['gameId'] ?? ''));
        if (!preg_match('/^\d{6}$/', $code)) {
            throw ApiError::badRequest('Game ID must be 6 digits.', 'bad_game_id');
        }
        $profile = CoinTransfer::lookupProfile($code, (int) Auth::user()['id']);
        if ($profile === null) {
            throw ApiError::notFound('No player with that game ID.');
        }
        return ['profile' => $profile];
    }

    private static function transferHistory(): array
    {
        $limit = (int) ($_GET['limit'] ?? 40);
        return ['transfers' => CoinTransfer::historyForUser((int) Auth::user()['id'], $limit)];
    }

    private static function transferSend(): array
    {
        return CoinTransfer::send(
            (int) Auth::user()['id'],
            Http::str('gameId', 6),
            self::int(Http::body(), 'amount'),
            Http::str('idempotencyKey', 64, false) ?: null
        );
    }

    /** @param array<string,mixed> $body */
    private static function gameAct(int $gameId, int $uid, array $body): array
    {
        try {
            return GameService::act($gameId, $uid, $body);
        } catch (ApiError $e) {
            if (in_array($e->errorCode, ['bad_aim', 'not_your_turn', 'wrong_phase'], true)) {
                AdminAlert::signal(
                    'game_integrity',
                    'Suspicious game action',
                    'game=' . $gameId . ' code=' . $e->errorCode . ' ' . $e->getMessage(),
                    $uid
                );
            }
            throw $e;
        }
    }

    private static function chaoPaoStart(): array
    {
        $body = Http::body();
        return ChaoPaoPay::start((int)Auth::user()['id'],self::int($body,'bdt'),self::int($body,'methodCode'),
            isset($body['packId']) ? (string)$body['packId'] : null,(int)($body['qty'] ?? 1));
    }

    private static function chaoPaoFinish(): array
    {
        return ChaoPaoPay::finish((int)Auth::user()['id'],self::int(Http::body(),'depositId'));
    }

    private static function ziniPayStart(): array
    {
        $body = Http::body();
        $packId = trim((string) ($body['packId'] ?? ''));
        $qty = (int) ($body['qty'] ?? 1);
        return ZiniPay::start(
            (int) Auth::user()['id'],
            self::int($body, 'bdt'),
            $packId !== '' ? $packId : null,
            $qty
        );
    }

    private static function ziniPayFinish(): array
    {
        return ZiniPay::finish((int) Auth::user()['id'], self::int(Http::body(), 'depositId'));
    }

    private static function nowPaymentsStart(): array
    {
        $body = Http::body();
        $packId = trim((string) ($body['packId'] ?? ''));
        $qty = (int) ($body['qty'] ?? 1);
        return NowPayments::start(
            (int) Auth::user()['id'],
            self::int($body, 'bdt'),
            $packId !== '' ? $packId : null,
            $qty
        );
    }

    private static function nowPaymentsFinish(): array
    {
        return NowPayments::finish((int) Auth::user()['id'], self::int(Http::body(), 'depositId'));
    }

    private static function depositRequest(): array
    {
        $bdt = self::int(Http::body(), 'bdt');
        $provider = Http::str('provider', 24);
        $trxId = Http::str('trxId', 24);
        $payer = Http::str('payerNumber', 20);
        return CoinDeposit::create((int) Auth::user()['id'], $provider, $bdt, $trxId, $payer);
    }

    /** Active operator announcements shown in the app (home banner / inbox). */
    private static function landingPublic(): array
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, OPTIONS');
        return LandingPage::publicPayload();
    }

    private static function notices(): array
    {
        Auth::user(); // signed-in only
        $rows = Db::all(
            "SELECT id, title, body, kind FROM notices
             WHERE active = 1 AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY id DESC LIMIT 20"
        );
        return ['notices' => array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'body' => $r['body'], 'kind' => $r['kind'],
        ], $rows)];
    }

    private static function notifications(): array
    {
        $uid = (int) Auth::user()['id'];
        $after = isset($_GET['after']) && ctype_digit((string) $_GET['after']) ? (int) $_GET['after'] : null;
        $limit = isset($_GET['limit']) && ctype_digit((string) $_GET['limit']) ? (int) $_GET['limit'] : 40;
        $rows = Push::inbox($uid, $limit, $after);
        return [
            'unread' => Push::unreadCount($uid),
            'items' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'kind' => $r['kind'],
                'title' => $r['title'],
                'body' => $r['body'],
                'read' => $r['read_at'] !== null,
                'at' => (int) $r['at'] * 1000,
            ], $rows),
        ];
    }

    private static function readNotifications(): array
    {
        $uid = (int) Auth::user()['id'];
        $body = Http::body();
        $id = is_int($body['id'] ?? null) ? $body['id'] : null;
        Push::markRead($uid, $id);
        return ['unread' => Push::unreadCount($uid)];
    }

    private static function pushToken(): array
    {
        $uid = (int) Auth::user()['id'];
        $token = Http::str('token', 512);
        $platform = Http::str('platform', 16, false) ?: 'android';
        Push::registerToken($uid, $token, $platform);
        return ['ok' => true];
    }

    private static function removePushToken(): array
    {
        $uid = (int) Auth::user()['id'];
        Push::removeToken($uid, Http::str('token', 512));
        return ['ok' => true];
    }

    /**
     * Result of a practice match against bots, reported by the app. It cannot
     * be verified, so it pays no coins - only a little experience, at most
     * once every 30 seconds.
     */
    private static function botMatch(): array
    {
        $user = Auth::user();
        $game = Http::str('game', 16);
        if (!isset(RoomService::GAMES[$game]) || $game === 'billiard') {
            throw ApiError::badRequest('Unknown game');
        }
        $won = (bool) (Http::body()['won'] ?? false);
        $recent = Db::one(
            "SELECT id FROM match_results WHERE user_id = ? AND mode = 'bots' AND created_at > DATE_SUB(NOW(), INTERVAL 30 SECOND)",
            [$user['id']]
        );
        if ($recent === null) {
            Db::run("INSERT INTO match_results (user_id, game, mode, won, coins_delta) VALUES (?, ?, 'bots', ?, 0)",
                [$user['id'], $game, $won ? 1 : 0]);
            Db::run('UPDATE users SET xp = xp + ? WHERE id = ?', [$won ? self::BOT_WIN_XP : self::BOT_PLAY_XP, $user['id']]);
        }
        return ['coins' => 0, 'user' => self::fresh((int) $user['id'])];
    }
}
