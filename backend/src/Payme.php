<?php
declare(strict_types=1);
namespace App;

/** Bangladesh hosted deposits. Orders share the deposit ledger, with immutable PM- IDs. */
final class Payme
{
    public const TYPES = ['bkash','nagad','bkash-native','bkash-merchant','bkash-send-money','nagad-send-money'];

    public static function config(): array
    {
        $r=Db::one("SELECT v FROM settings WHERE k='payme'");
        return array_replace(['active'=>false,'merchantCode'=>'','secretKey'=>'','bkashType'=>'bkash','nagadType'=>'nagad','cashierHosts'=>'cashier.payme.com'], $r ? (json_decode($r['v'],true) ?: []) : []);
    }

    public static function save(array $c): void
    {
        $out=['active'=>!empty($c['active'])];
        foreach(['merchantCode','secretKey','bkashType','nagadType','cashierHosts'] as $k) $out[$k]=trim((string)($c[$k]??''));
        if(!in_array($out['bkashType'],['bkash','bkash-native','bkash-merchant','bkash-send-money'],true)
            || !in_array($out['nagadType'],['nagad','nagad-send-money'],true)) throw ApiError::badRequest('Invalid Payme payment channel.');
        foreach(explode(',', $out['cashierHosts']) as $host) {
            if(!preg_match('/^(?=.{4,253}$)[a-z0-9]+(?:[.-][a-z0-9]+)*\.[a-z]{2,}$/D',$host) || filter_var($host,FILTER_VALIDATE_IP)) throw ApiError::badRequest('Enter exact lowercase cashier hostnames separated by commas.');
        }
        if($out['active'] && ($out['merchantCode']==='' || $out['secretKey']==='')) throw ApiError::badRequest('Payme merchant code and secret are required.');
        Db::run("INSERT INTO settings(k,v) VALUES('payme',?) ON DUPLICATE KEY UPDATE v=VALUES(v)",[json_encode($out)]);
    }

    public static function active(): bool {return !empty(self::config()['active']);}

    /** Payme signs every non-empty scalar, dynamically; zero and false are not empty. */
    public static function sign(array $data,string $secret): string
    {
        unset($data['sign']);ksort($data,SORT_STRING);$pairs=[];
        foreach($data as $k=>$v) {
            if($v===null || $v==='') continue;
            if(!is_scalar($v)) throw ApiError::badRequest('Invalid signature fields.');
            $pairs[]=$k.'='.(is_bool($v)?($v?'true':'false'):(string)$v);
        }
        return strtoupper(md5(implode('&',$pairs).'&key='.$secret));
    }

    public static function verify(array $data,string $signature,string $secret): bool
    {
        return $secret!=='' && preg_match('/^[A-F0-9]{32}$/D',$signature)===1 && hash_equals(self::sign($data,$secret),$signature);
    }

    public static function request(string $path,array $body,bool $diagnostic=false): array
    {
        $c=self::config();
        if($c['merchantCode']==='' || $c['secretKey']==='') throw ApiError::badRequest('Payme is not configured.');
        $body+=['country_code'=>'BD','merchant_code'=>$c['merchantCode']];
        $body['sign']=self::sign($body,$c['secretKey']);
        $ch=curl_init('https://api.payme.win/api/'.$path);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
        $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        $r=is_string($raw)?json_decode($raw,true):null;
        if($http!==200 || !is_array($r) || (string)($r['code']??'')!=='0' || ($r['status']??false)!==true) {
            $whitelist=is_array($r) && str_contains(strtolower((string)($r['message']??'')),'not in whitelist');
            if($diagnostic && $whitelist && preg_match('/\bip:\s*([0-9a-fA-F:.]+)\s+not in whitelist/i',(string)$r['message'],$m) && filter_var($m[1],FILTER_VALIDATE_IP)) {
                throw ApiError::conflict('Payme requires this server outgoing IP in the merchant whitelist: '.$m[1], 'payme_ip_whitelist');
            }
            if($diagnostic && is_array($r)) {
                $message=mb_substr(str_replace([$c['secretKey'],$c['merchantCode']], '[redacted]',strip_tags((string)($r['message']??$r['msg']??'Request failed'))),0,240);
                throw ApiError::conflict('Payme diagnostic: '.$message,'payme_gateway');
            }
            throw ApiError::conflict($whitelist?'Payme server IP is not whitelisted. Ask the administrator to check the gateway connection.':'Payme could not complete this request. Please try again.', $whitelist?'payme_ip_whitelist':'payme_gateway');
        }
        return $r;
    }

    public static function checkConnection(): string
    {
        $r=self::request('queryBalance',[],true);
        if(($r['BD']['currency']??'')!=='BDT') throw ApiError::conflict('Payme Bangladesh/BDT balance is unavailable.');
        return 'Payme Bangladesh/BDT connection verified. No payment was created.';
    }

    /** Admin diagnostic only: a fixed 100 BDT unpaid order, never a payout or wallet credit. */
    public static function demoCheckout(string $method): string
    {
        if(!in_array($method,['bkash','nagad'],true))throw ApiError::badRequest('Payme supports bKash and Nagad demos only.');
        $c=self::config();$order='TEST-'.bin2hex(random_bytes(12));$base=rtrim(Config::get('APP_URL',''),'/');
        if(!str_starts_with($base,'https://'))throw ApiError::badRequest('HTTPS callback URL is required.');
        $r=self::request('payin',['order_no'=>$order,'order_amount'=>'100','pay_type'=>$c[$method.'Type'],
            'notify_url'=>$base.'/webhooks/payme/demo'],true);
        self::validate($r,['order_id'=>$order,'method_code'=>$method==='bkash'?101:102,'bdt_amount'=>100],$c['merchantCode'],false,true);
        $url=self::checkoutUrl((string)($r['pay_url']??''),$c['cashierHosts']);
        return $method.' 100 BDT unpaid demo created. Order: '.$order.'. Cashier host: '.parse_url($url,PHP_URL_HOST).'. No money sent or coins credited.';
    }

    public static function demoWebhook(array $body): void
    {
        $r=$body['transdata']??null;$c=self::config();
        if(!is_array($r) || !self::verify($r,(string)($body['sign']??''),$c['secretKey'])
            || !str_starts_with((string)($r['order_no']??''),'TEST-') || ($r['merchant_code']??'')!==$c['merchantCode']
            || ($r['country_code']??'')!=='BD')throw new ApiError(400,'invalid_signature','Invalid demo callback.');
        // Diagnostic orders do not belong to any player and can never credit a wallet.
    }

    public static function money(mixed $value): int
    {
        if(!is_int($value) && !is_string($value)) throw ApiError::badRequest('Invalid Payme amount.');
        if(!preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,6}))?$/D',(string)$value,$m)) throw ApiError::badRequest('Invalid Payme amount.');
        $fraction=str_pad($m[2]??'',6,'0');
        if(substr($fraction,2)!=='0000') throw ApiError::badRequest('Payme amount requires fractional-cent review.');
        return (int)$m[1]*100+(int)substr($fraction,0,2);
    }

    public static function validate(array $r,array $row,string $merchant,bool $completed=false,bool $demo=false): void
    {
        if(($r['order_no']??'')!==$row['order_id'] || !str_starts_with($row['order_id'],$demo?'TEST-':'PM-')
            || ($r['merchant_code']??'')!==$merchant || ($r['country_code']??'')!=='BD'
            || !in_array($r['pay_type']??'',self::TYPES,true)
            || !str_starts_with($r['pay_type'],(int)$row['method_code']===101?'bkash':'nagad')
            || !is_string($r['plat_order_no']??null) || $r['plat_order_no']===''
            || (!empty($row['transaction_id']) && $r['plat_order_no']!==$row['transaction_id'])
            || self::money($r['order_amount']??null)!==(int)$row['bdt_amount']*100
            || (isset($r['origin_order_amount']) && self::money($r['origin_order_amount'])!==(int)$row['bdt_amount']*100)
            || ($completed && ($r['order_status']??'')!=='success')) throw ApiError::conflict('Payme payment details do not match this order.','payme_mismatch');
    }

    public static function checkoutUrl(string $url,string $hosts): string
    {
        $p=parse_url($url);
        if(!$p || ($p['scheme']??'')!=='https' || !in_array(strtolower($p['host']??''),explode(',',$hosts),true)
            || isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port']!==443)) throw ApiError::conflict('Payme returned an unapproved checkout host. Ask the administrator to verify the cashier domain.','payme_checkout');
        return $url;
    }

    public static function start(int $uid,int $bdt,int $method,?string $pack,int $qty): array
    {
        if(!self::active()) throw ApiError::badRequest('Payme deposits are disabled.');
        if(!in_array($method,[101,102],true)) throw ApiError::badRequest('Payme currently supports bKash and Nagad deposits.');
        $limits=CoinDeposit::config();
        if($bdt<$limits['minBdt'] || $bdt>$limits['maxBdt']) throw ApiError::badRequest('Payment amount is outside the allowed limits.');
        $u=Db::one('SELECT id FROM users WHERE id=? AND is_guest=0 AND is_bot=0 AND banned=0',[$uid]);if(!$u)throw ApiError::unauthorized();
        ChaoPaoPay::ensureTable();
        $pending=Db::one("SELECT COUNT(*) n FROM chaopaopay_deposits WHERE user_id=? AND credited=0 AND status IN ('created','pending','processing') AND created_at>DATE_SUB(NOW(),INTERVAL 1 HOUR)",[$uid]);
        if((int)$pending['n']>=5)throw ApiError::conflict('You already have pending payments. Check payment status first.');
        $base=rtrim(Config::get('APP_URL',''),'/');if(!str_starts_with($base,'https://'))throw ApiError::badRequest('Server payment URL must use HTTPS.');
        $credit=CoinDeposit::creditCoinsForBdt($bdt,$pack,$qty);$order='PM-'.bin2hex(random_bytes(16));$c=self::config();
        Db::run('INSERT INTO chaopaopay_deposits(user_id,order_id,method_code,bdt_amount,coins,base_coins,bonus_coins,pack_id) VALUES(?,?,?,?,?,?,?,?)',[$uid,$order,$method,$bdt,$credit['coins'],$credit['base'],$credit['bonus'],$credit['packId']]);$id=Db::lastId();
        try {
            $r=self::request('payin',['order_no'=>$order,'order_amount'=>(string)$bdt,'pay_type'=>$c[$method===101?'bkashType':'nagadType'],'notify_url'=>$base.'/webhooks/payme','return_url'=>$base.'/deposit/chaopaopay/return?deposit='.$id]);
            self::validate($r,['order_id'=>$order,'method_code'=>$method,'bdt_amount'=>$bdt],$c['merchantCode']);
            $url=self::checkoutUrl((string)($r['pay_url']??''),$c['cashierHosts']);
            Db::run("UPDATE chaopaopay_deposits SET transaction_id=?,payment_url=?,status=IF(credited=1,status,'pending') WHERE id=? AND (transaction_id IS NULL OR transaction_id=?)",[$r['plat_order_no'],$url,$id,$r['plat_order_no']]);
        }catch(\Throwable $e){Db::run("UPDATE chaopaopay_deposits SET status='create_error' WHERE id=? AND credited=0",[$id]);throw $e;}
        return ['deposit'=>['id'=>$id],'paymentUrl'=>$url,'returnPath'=>'/deposit/chaopaopay/return'];
    }

    public static function finish(int $uid,int $id): array
    {
        ChaoPaoPay::ensureTable();$row=Db::one('SELECT * FROM chaopaopay_deposits WHERE id=? AND user_id=?',[$id,$uid]);
        if(!$row || !str_starts_with($row['order_id'],'PM-'))throw ApiError::notFound('Payme session not found.');
        if(!(int)$row['credited']) {
            $r=self::request('payinOrderQuery',['order_no'=>$row['order_id']]);$c=self::config();
            if(!self::verify($r,(string)($r['sign']??''),$c['secretKey']))throw ApiError::conflict('Invalid Payme status signature.');
            self::validate($r,$row,$c['merchantCode']);
            if(($r['order_status']??'')!=='success')throw ApiError::conflict('Payment is not completed yet. Check again after paying.','chaopao_pending');
            self::settle($r);
        }
        return ['deposit'=>['id'=>$id,'status'=>'completed'],'user'=>Auth::publicUser(Db::one('SELECT * FROM users WHERE id=?',[$uid]))];
    }

    private static function settle(array $r): void
    {
        Finance::setup();Economy::ensureBoardColumns();$c=self::config();
        Db::transaction(static function()use($r,$c):void {
            $row=Db::one('SELECT * FROM chaopaopay_deposits WHERE order_id=? FOR UPDATE',[$r['order_no']]);if(!$row)throw ApiError::notFound('Payme session not found.');
            self::validate($r,$row,$c['merchantCode'],true);
            $fee=self::money($r['mc_order_change_fee']??null)+self::money($r['mc_order_single_fee']??null);$paid=(int)$row['bdt_amount']*100;
            if($fee>$paid)throw ApiError::conflict('Invalid Payme fee.');
            if((int)$row['credited'])return;
            Economy::move((int)$row['user_id'],(int)$row['coins'],'chaopao:'.$row['id']);
            Db::run("UPDATE chaopaopay_deposits SET credited=1,status='completed',transaction_id=?,paid_cents=?,fee_cents=?,net_cents=?,payment_reference=?,completed_at=NOW() WHERE id=?",[$r['plat_order_no'],$paid,$fee,$paid-$fee,$r['txn_id']??null,$row['id']]);
            if($fee>0)Db::run("INSERT INTO finance_expenses(request_key,amount_cents,category,reference,note,actor) VALUES(?,?,'gateway_fee',?,?,'Payme')",[md5('chaopao:'.$row['id']),$fee,'chaopao:'.$row['id'],'Payme merchant fee for '.$row['order_id']]);
        });
    }

    public static function webhook(array $body): void
    {
        $r=$body['transdata']??null;$c=self::config();
        if(!is_array($r) || !self::verify($r,(string)($body['sign']??''),$c['secretKey']))throw new ApiError(400,'invalid_signature','Invalid Payme callback signature.');
        ChaoPaoPay::ensureTable();$row=Db::one('SELECT * FROM chaopaopay_deposits WHERE order_id=?',[(string)($r['order_no']??'')]);
        if(!$row)throw ApiError::notFound('Payme session not found.');self::validate($r,$row,$c['merchantCode']);
        // Never credit solely from callback data; query independently and verify its signature.
        if(($r['order_status']??'')==='success')self::finish((int)$row['user_id'],(int)$row['id']);
    }
}
