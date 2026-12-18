<?php
declare(strict_types=1);

namespace App;

/** Hosted BDT checkout. Merchant credentials never leave the backend. */
final class ChaoPaoPay
{
    private const API = 'https://chaopaopay.com/api/v1';
    public const CHANNELS = [101 => 'bKash', 102 => 'Nagad', 103 => 'Rocket'];

    public static function config(): array
    {
        $row = Db::one("SELECT v FROM settings WHERE k='chaopaopay'");
        $c = $row ? json_decode($row['v'], true) : [];
        return array_replace(['enabled'=>false,'merchantId'=>'','apiKey'=>'','secretKey'=>''], is_array($c) ? $c : []);
    }

    public static function save(array $c): void
    {
        $out = ['enabled'=>!empty($c['enabled'])];
        foreach (['merchantId','apiKey','secretKey'] as $key) $out[$key] = trim((string) ($c[$key] ?? ''));
        if ($out['enabled'] && ($out['merchantId']==='' || $out['apiKey']==='' || $out['secretKey']==='')) {
            throw ApiError::badRequest('Merchant ID, API key and webhook secret are required.');
        }
        Db::run("INSERT INTO settings(k,v) VALUES('chaopaopay',?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [json_encode($out)]);
    }

    public static function enabled(): bool
    {
        $c = self::config();
        return !empty($c['enabled']) && $c['merchantId']!=='' && $c['apiKey']!=='' && $c['secretKey']!=='';
    }

    public static function payoutConfigured(): bool
    {
        $c=self::config();
        return $c['merchantId']!=='' && $c['apiKey']!=='' && $c['secretKey']!=='';
    }

    public static function createPayout(array $body): array
    {
        return self::request('/payout/create.php',$body);
    }

    public static function payoutStatus(string $order): array
    {
        return self::request('/transaction/status.php',['trx_id'=>$order],false,8);
    }

    public static function payoutBalance(): array
    {
        return self::request('/merchant/balance.php',[],true,8);
    }

    public static function ensureTable(): void
    {
        Db::run("CREATE TABLE IF NOT EXISTS chaopaopay_deposits (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL, order_id VARCHAR(64) NOT NULL UNIQUE,
            transaction_id VARCHAR(100) NULL UNIQUE, method_code INT NOT NULL,
            bdt_amount INT NOT NULL, coins INT NOT NULL, base_coins INT NOT NULL, bonus_coins INT NOT NULL,
            pack_id VARCHAR(32) NULL, status VARCHAR(24) NOT NULL DEFAULT 'created',
            payment_url TEXT NULL, credited TINYINT NOT NULL DEFAULT 0,
            fee_cents BIGINT NOT NULL DEFAULT 0, paid_cents BIGINT NOT NULL DEFAULT 0,
            net_cents BIGINT NOT NULL DEFAULT 0, payment_reference VARCHAR(120) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, completed_at DATETIME NULL,
            INDEX user_date(user_id,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function request(string $path, array $body = [], bool $get = false, int $timeout=20): array
    {
        $c = self::config();
        if ($c['merchantId']==='' || $c['apiKey']==='') throw ApiError::badRequest('Payment gateway is not configured.');
        $ch = curl_init(self::API . $path);
        $options = [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>min(8,$timeout), CURLOPT_TIMEOUT=>$timeout,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-API-Key: '.$c['apiKey'],'X-Merchant-ID: '.$c['merchantId']]];
        if (!$get) $options += [CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR)];
        curl_setopt_array($ch,$options);
        $raw = curl_exec($ch);
        $http = (int) curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        $result = is_string($raw) ? json_decode($raw,true) : null;
        if ($http<200 || $http>=300 || !is_array($result) || ($result['success'] ?? false)!==true || !is_array($result['data'] ?? null)) {
            // Explain the provider's channel limits without reflecting arbitrary response text.
            $message = is_array($result) ? ($result['message'] ?? null) : null;
            if ($http===503 && is_string($message) && preg_match('/^No active channel available for this method and amount\. Allowed range: ([0-9,]+) - ([0-9,]+) BDT$/D',$message,$range)) {
                $min=(int)str_replace(',','',$range[1]);
                $max=(int)str_replace(',','',$range[2]);
                if ($min>0 && $max>=$min && $max<=100000000) {
                    throw ApiError::conflict('This payment method currently accepts '.number_format($min).' - '.number_format($max).' BDT. Please choose an amount in this range.', 'chaopao_amount_unavailable');
                }
            }
            // Do not reflect gateway bodies, credentials or transport diagnostics to players.
            throw ApiError::conflict('Payment gateway could not complete this request. Please try again.', 'chaopao_gateway');
        }
        return $result['data'];
    }

    public static function checkConnection(): void
    {
        self::request('/merchant/balance.php',[],true);
    }

    public static function start(int $userId, int $bdt, int $method, ?string $packId, int $qty): array
    {
        if (!in_array($method,[101,102],true)) throw ApiError::badRequest('Choose bKash or Nagad. Rocket is currently disabled.');
        if (Payme::active()) return Payme::start($userId,$bdt,$method,$packId,$qty);
        if (!self::enabled()) throw ApiError::badRequest('Online payment is not available.', 'chaopao_disabled');
        if (!isset(self::CHANNELS[$method])) throw ApiError::badRequest('Choose bKash or Nagad.');
        $dep = CoinDeposit::config();
        if ($bdt<(int)$dep['minBdt'] || $bdt>(int)$dep['maxBdt']) throw ApiError::badRequest('Payment amount is outside the allowed limits.', 'bad_amount');
        $user = Db::one('SELECT id,display_name,phone FROM users WHERE id=? AND is_guest=0 AND is_bot=0 AND banned=0',[$userId]);
        if (!$user) throw ApiError::unauthorized();
        $base = rtrim(Config::get('APP_URL',''),'/');
        if (!str_starts_with($base,'https://')) throw ApiError::badRequest('Server payment URL must use HTTPS.');
        self::ensureTable();
        $pending = Db::one("SELECT COUNT(*) AS n FROM chaopaopay_deposits WHERE user_id=? AND credited=0 AND status IN ('created','pending','processing') AND created_at>DATE_SUB(NOW(),INTERVAL 1 HOUR)",[$userId]);
        if ((int)$pending['n']>=5) throw ApiError::conflict('You already have pending payments. Check payment status first.');
        $credit = CoinDeposit::creditCoinsForBdt($bdt,$packId,$qty);
        $order = 'PIKO-'.bin2hex(random_bytes(16));
        Db::run('INSERT INTO chaopaopay_deposits(user_id,order_id,method_code,bdt_amount,coins,base_coins,bonus_coins,pack_id) VALUES(?,?,?,?,?,?,?,?)',
            [$userId,$order,$method,$bdt,$credit['coins'],$credit['base'],$credit['bonus'],$credit['packId']]);
        $id = Db::lastId();
        try {
            $data = self::request('/payin/create.php',[
                'trx_id'=>$order,'amount'=>$bdt,'method_code'=>$method,'customer_name'=>$user['display_name'],
                'customer_phone'=>$user['phone'],'description'=>'PikoPe coin purchase',
                'callback_url'=>$base.'/webhooks/chaopaopay',
                'return_url'=>$base.'/deposit/chaopaopay/return?deposit='.$id,
            ]);
            $url = self::validateCheckout($data,$order,$bdt);
            $transaction = (string) ($data['transaction_id'] ?? '');
            Db::run("UPDATE chaopaopay_deposits SET transaction_id=?,payment_url=?,status=IF(credited=1,status,'pending') WHERE id=? AND (transaction_id IS NULL OR transaction_id=?)",[$transaction,$url,$id,$transaction]);
        } catch (\Throwable $e) {
            Db::run("UPDATE chaopaopay_deposits SET status='create_error' WHERE id=? AND credited=0",[$id]);
            throw $e;
        }
        return ['deposit'=>['id'=>$id],'paymentUrl'=>$url,'returnPath'=>'/deposit/chaopaopay/return'];
    }

    /** Validate merchant-authenticated checkout data before redirecting a player. */
    public static function validateCheckout(array $data, string $order, int $bdt): string
    {
        $url = is_string($data['payment_url'] ?? null) ? $data['payment_url'] : '';
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        // This exact external host was returned by the merchant-authenticated status API.
        // The provider currently uses either its documented gateway host or the
        // merchant-authenticated cashier host. Keep these exact external hosts
        // allowlisted; never accept an arbitrary URL returned by the gateway.
        $trusted = in_array($host, ['gateway.chaopaopay.dev','pay.fstqbs4qvv.com','payment.googlolonline.com','cashier.s999-ban.com'], true);
        foreach (['chaopaopay.com','chaopaopay.dev','chaopaopay.site'] as $domain) {
            if ($host===$domain || str_ends_with($host,'.'.$domain)) $trusted=true;
        }
        if (!$trusted || ($parts['scheme'] ?? '')!=='https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port']!==443)
            || !is_string($data['transaction_id'] ?? null) || $data['transaction_id']===''
            || ($data['trx_id'] ?? '')!==$order || ($data['currency'] ?? '')!=='BDT'
            || self::money($data['amount'] ?? null)!==$bdt*100) {
            throw ApiError::conflict('Payment gateway returned an invalid checkout.', 'chaopao_checkout');
        }
        return $url;
    }

    /** Integer cents; rejects partial, negative, missing and malformed values. */
    public static function money(mixed $value): int
    {
        if (!is_int($value) && !is_float($value) && !is_string($value)) throw ApiError::badRequest('Invalid payment amount.');
        $s = (string)$value;
        if (!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$s)) throw ApiError::badRequest('Invalid payment amount.');
        [$whole,$fraction] = array_pad(explode('.',$s),2,'');
        return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }

    public static function signedFields(array $data): array
    {
        foreach (['transaction_id','trx_id','type','currency','status','amount','paid_amount','fee','net_amount','gateway_trx_id','gateway_payment_trx_id'] as $field) {
            if (!array_key_exists($field,$data)) throw ApiError::badRequest('Incomplete payment verification.');
        }
        $money = static fn($v) => number_format(self::money($v)/100,2,'.','');
        return [$data['transaction_id'],$data['trx_id'],$data['type'],$data['currency'],$data['status'],
            $money($data['amount']),$data['paid_amount']===null ? null : $money($data['paid_amount']),
            $money($data['fee']),$money($data['net_amount']),$data['gateway_trx_id'],$data['gateway_payment_trx_id']];
    }

    public static function verifySignature(array $data, string $secret): bool
    {
        if ($secret==='' || ($data['signature_version'] ?? null)!==2 || !is_string($data['signature_v2'] ?? null)) return false;
        try {
            $expected = hash_hmac('sha256',json_encode(self::signedFields($data),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$secret);
            return hash_equals($expected,$data['signature_v2']);
        } catch (\Throwable) { return false; }
    }

    public static function validateCompleted(array $data, array $row): void
    {
        if (str_starts_with($row['order_id'],'PM-') || ($data['type'] ?? '')!=='payin' || ($data['currency'] ?? '')!=='BDT' || ($data['status'] ?? '')!=='completed'
            || ($data['trx_id'] ?? '')!==$row['order_id'] || empty($data['transaction_id'])
            || (!empty($row['transaction_id']) && $data['transaction_id']!==$row['transaction_id'])
            || self::money($data['amount'] ?? null)!==(int)$row['bdt_amount']*100
            || self::money($data['paid_amount'] ?? null)!==(int)$row['bdt_amount']*100
            || self::money($data['fee'] ?? null)+self::money($data['net_amount'] ?? null)!==self::money($data['paid_amount'])) {
            throw ApiError::conflict('Payment details do not match this order.', 'chaopao_mismatch');
        }
    }

    private static function settle(array $verified): array
    {
        Finance::setup();
        Economy::ensureBoardColumns();
        $result = Db::transaction(static function () use ($verified): array {
            $row = Db::one('SELECT * FROM chaopaopay_deposits WHERE order_id=? FOR UPDATE',[(string)($verified['trx_id'] ?? '')]);
            if (!$row) throw ApiError::notFound('Payment session not found.');
            self::validateCompleted($verified,$row);
            if (!(int)$row['credited']) {
                Economy::move((int)$row['user_id'],(int)$row['coins'],'chaopao:'.$row['id']);
                $fee = self::money($verified['fee']);
                Db::run("UPDATE chaopaopay_deposits SET credited=1,status='completed',transaction_id=?,fee_cents=?,paid_cents=?,net_cents=?,payment_reference=?,completed_at=NOW() WHERE id=?",
                    [$verified['transaction_id'],$fee,self::money($verified['paid_amount']),self::money($verified['net_amount']),$verified['gateway_payment_trx_id'] ?? null,$row['id']]);
                if ($fee>0) Db::run("INSERT INTO finance_expenses(request_key,amount_cents,category,reference,note,actor) VALUES(?,?,'gateway_fee',?,?,'ChaoPaoPay')",
                    [md5('chaopao:'.$row['id']),$fee,'chaopao:'.$row['id'],'ChaoPaoPay merchant fee for '.$row['order_id']]);
            }
            return ['deposit'=>['id'=>(int)$row['id'],'status'=>'completed'],'userId'=>(int)$row['user_id']];
        });
        $userId=$result['userId'];
        unset($result['userId']);
        $result['user']=Auth::publicUser(Db::one('SELECT * FROM users WHERE id=?',[$userId]));
        return $result;
    }

    public static function finish(int $userId, int $id): array
    {
        self::ensureTable();
        $row = Db::one('SELECT * FROM chaopaopay_deposits WHERE id=? AND user_id=?',[$id,$userId]);
        if (!$row) throw ApiError::notFound('Payment session not found.');
        if (str_starts_with($row['order_id'],'PM-')) return Payme::finish($userId,$id);
        if ((int)$row['credited']) return ['deposit'=>['id'=>$id,'status'=>'completed'],'user'=>Auth::publicUser(Db::one('SELECT * FROM users WHERE id=?',[$userId]))];
        $verified = self::request('/transaction/status.php',['trx_id'=>$row['order_id']]);
        if (($verified['status'] ?? '')!=='completed') {
            throw ApiError::conflict('Payment is not completed yet. Check again after paying.', 'chaopao_pending');
        }
        return self::settle($verified);
    }

    public static function webhook(array $data): array
    {
        $c = self::config();
        if (!self::verifySignature($data,(string)$c['secretKey'])) throw new ApiError(400,'invalid_signature','Invalid payment signature.');
        if (($data['type'] ?? '')!=='payin') throw ApiError::badRequest('Unsupported payment type.');
        self::ensureTable();
        if (($data['status'] ?? '')!=='completed') {
            if (!in_array($data['status'],['pending','processing','failed','cancelled','refunded'],true)) throw ApiError::badRequest('Unknown payment status.');
            $row=Db::one('SELECT * FROM chaopaopay_deposits WHERE order_id=?',[$data['trx_id']]);
            if (!$row || $data['currency']!=='BDT' || self::money($data['amount'])!==(int)$row['bdt_amount']*100
                || (!empty($row['transaction_id']) && $row['transaction_id']!==$data['transaction_id'])) throw ApiError::conflict('Payment reference mismatch.');
            Db::run('UPDATE chaopaopay_deposits SET status=? WHERE id=? AND credited=0',[$data['status'],$row['id']]);
            return ['success'=>true];
        }
        // Signed callback plus an independent merchant-authenticated status query.
        $verified = self::request('/transaction/status.php',['trx_id'=>$data['trx_id']]);
        if (($verified['transaction_id'] ?? null)!==$data['transaction_id']) throw ApiError::conflict('Payment reference mismatch.');
        self::settle($verified);
        return ['success'=>true];
    }

    public static function returnHtml(): never
    {
        $id = max(0,(int)($_GET['deposit'] ?? 0));
        $web = rtrim(Config::get('WEB_APP_URL','https://pikope.com'),'/');
        $url = $web.'/?chaopao_deposit='.$id;
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><html><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="0;url=',htmlspecialchars($url,ENT_QUOTES,'UTF-8'),'">',
            '<title>PikoPe payment status</title><body><p>Checking payment. Return to PikoPe to verify your coin balance.</p><a href="',htmlspecialchars($url,ENT_QUOTES,'UTF-8'),'">Return to PikoPe</a></body></html>';
        exit;
    }
}
