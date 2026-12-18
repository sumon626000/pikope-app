<?php
declare(strict_types=1);

namespace App;

/** Durable redeem payouts. Only queued orders may be submitted, exactly once. */
final class ChaoPaoPayout
{
    private static bool $ready=false;

    public static function ensureTable(): void
    {
        if (self::$ready) return;
        Db::run("CREATE TABLE IF NOT EXISTS chaopaopay_payouts (
            redeem_id BIGINT UNSIGNED PRIMARY KEY, order_id VARCHAR(64) NOT NULL UNIQUE,
            transaction_id VARCHAR(100) NULL UNIQUE, state VARCHAR(24) NOT NULL DEFAULT 'queued',
            error_code VARCHAR(64) NULL, fee_cents BIGINT NOT NULL DEFAULT 0,
            gateway_fee_cents BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, sent_at DATETIME NULL,
            checked_at DATETIME NULL, completed_at DATETIME NULL,
            INDEX payout_state(state,checked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::run("CREATE TABLE IF NOT EXISTS redeem_submit_keys (
            user_id BIGINT UNSIGNED NOT NULL, request_key VARCHAR(80) NOT NULL,
            redeem_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(user_id,request_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$ready=true;
    }

    public static function automatic(int $bdt, array $config): bool
    {
        return !empty($config['autoPayoutEnabled']) && (int)$config['autoPayoutLimit']>0
            && $bdt<=(int)$config['autoPayoutLimit'] && ChaoPaoPay::payoutConfigured();
    }

    /** Caller holds the redeem row lock; setup must precede its transaction. */
    public static function queue(int $redeemId): void
    {
        Db::run('INSERT INTO chaopaopay_payouts(redeem_id,order_id) VALUES(?,?)',
            [$redeemId,'PIKO-OUT-'.bin2hex(random_bytes(16))]);
    }

    public static function metadata(int $id): ?array
    {
        self::ensureTable();
        return Db::one('SELECT * FROM chaopaopay_payouts WHERE redeem_id=?',[$id]);
    }

    /** Optional transport is for isolated integration tests; HTTP never supplies it. */
    public static function dispatch(int $id, ?callable $transport=null): void
    {
        Finance::setup();
        if (empty(Redeem::config()['autoPayoutEnabled']) || !ChaoPaoPay::payoutConfigured()) return;
        $pending=self::metadata($id);
        if (!$pending || $pending['state']!=='queued') return;
        $request=Db::one('SELECT bdt_amount,wallet_provider FROM redeem_requests WHERE id=?',[$id]);
        if ($request && !isset(Redeem::ACTIVE_PROVIDERS[$request['wallet_provider']])) {
            Db::run("UPDATE chaopaopay_payouts SET error_code='wallet_disabled',checked_at=NOW() WHERE redeem_id=? AND state='queued'",[$id]);
            return;
        }
        try {
            $balance=$transport ? $transport('balance',[]) : ChaoPaoPay::payoutBalance();
            if (($balance['can_payout']??false)!==true || ChaoPaoPay::money($balance['available_balance']??null)<(int)$request['bdt_amount']*100) {
                Db::run("UPDATE chaopaopay_payouts SET error_code='gateway_balance_low',checked_at=NOW() WHERE redeem_id=? AND state='queued'",[$id]);
                return;
            }
        } catch (\Throwable) {
            Db::run("UPDATE chaopaopay_payouts SET error_code='gateway_check_failed',checked_at=NOW() WHERE redeem_id=? AND state='queued'",[$id]);
            return;
        }
        $row=Db::transaction(static function()use($id):?array {
            $r=Db::one('SELECT * FROM redeem_requests WHERE id=? FOR UPDATE',[$id]);
            $p=Db::one('SELECT * FROM chaopaopay_payouts WHERE redeem_id=? FOR UPDATE',[$id]);
            if (!$r || $r['status']!=='approved' || !$p || $p['state']!=='queued') return null;
            if (Db::one('SELECT redeem_id FROM finance_payouts WHERE redeem_id=?',[$id])) throw ApiError::conflict('This request is already paid.');
            Db::run("UPDATE chaopaopay_payouts SET state='sending',sent_at=NOW(),error_code=NULL WHERE redeem_id=?",[$id]);
            return $r+['order_id'=>$p['order_id']];
        });
        if (!$row) return;
        try {
            $base=rtrim(Config::get('APP_URL',''),'/');
            if (!str_starts_with($base,'https://')) throw ApiError::badRequest('Payout callback must use HTTPS.');
            $user=Db::one('SELECT display_name FROM users WHERE id=?',[(int)$row['user_id']]);
            $body=['trx_id'=>$row['order_id'],'amount'=>(int)$row['bdt_amount'],
                'method_code'=>['bkash'=>101,'nagad'=>102,'rocket'=>103][$row['wallet_provider']],
                'account_number'=>'0'.$row['wallet_number'],'account_name'=>$user['display_name'],
                'notify_url'=>$base.'/webhooks/chaopaopay/payout','description'=>'PikoPe redeem #'.$id];
            $data=$transport ? $transport('create',$body) : ChaoPaoPay::createPayout($body);
            self::validate($data,$row,null,false);
            Db::run("UPDATE chaopaopay_payouts SET transaction_id=?,state='pending',error_code=NULL
                WHERE redeem_id=? AND state='sending' AND (transaction_id IS NULL OR transaction_id=?)",
                [$data['transaction_id'],$id,$data['transaction_id']]);
        } catch (\Throwable) {
            // A timeout may occur after acceptance. Never resend or refund on uncertainty.
            Db::run("UPDATE chaopaopay_payouts SET state='uncertain',error_code='verification_required'
                WHERE redeem_id=? AND state='sending'",[$id]);
        }
    }

    public static function validate(array $data, array $r, ?array $p, bool $status=true): void
    {
        if (($data['trx_id']??'')!==($p['order_id']??$r['order_id']??'')
            || !is_string($data['transaction_id']??null) || $data['transaction_id']===''
            || (!empty($p['transaction_id']) && $data['transaction_id']!==$p['transaction_id'])
            || ($data['currency']??'')!=='BDT' || ChaoPaoPay::money($data['amount']??null)!==(int)$r['bdt_amount']*100
            || ($status && ($data['type']??'')!=='payout')
            || !in_array($data['status']??'', ['pending','processing','completed','failed','cancelled','refunded'],true)) {
            throw ApiError::conflict('Payout verification does not match this redeem.','payout_mismatch');
        }
        if (($data['status']??'')==='completed' && $status) {
            if (ChaoPaoPay::money($data['paid_amount']??null)!==(int)$r['bdt_amount']*100
                || ChaoPaoPay::money($data['net_amount']??null)!==(int)$r['bdt_amount']*100) {
                throw ApiError::conflict('Payout recipient amount does not match.','payout_mismatch');
            }
            ChaoPaoPay::money($data['fee']??null);
            if (isset($data['gateway_fee'])) ChaoPaoPay::money($data['gateway_fee']);
        }
        if ($status && in_array($data['status']??'', ['failed','cancelled','refunded'],true)
            && ($data['paid_amount']??null)!==null && ChaoPaoPay::money($data['paid_amount'])!==0) {
            throw ApiError::conflict('A partial payout needs provider review; coins remain held.','payout_partial');
        }
    }

    /** Applies only a merchant-authenticated status lookup, never a client status. */
    private static function applyVerified(int $id, array $data): void
    {
        Finance::setup();
        Economy::ensureBoardColumns();
        Db::transaction(static function()use($id,$data):void {
            $r=Db::one('SELECT * FROM redeem_requests WHERE id=? FOR UPDATE',[$id]);
            $p=Db::one('SELECT * FROM chaopaopay_payouts WHERE redeem_id=? FOR UPDATE',[$id]);
            if (!$r || !$p || $p['state']==='queued') throw ApiError::notFound('Submitted payout not found.');
            self::validate($data,$r,$p);
            if (in_array($p['state'],['completed','refunded'],true)) return;
            if ($r['status']!=='approved') throw ApiError::conflict('Payout redeem is not approved.');
            $state=$data['status'];
            if ($state==='completed') {
                $reference=$data['transaction_id'];
                Db::run('INSERT INTO finance_payouts(redeem_id,provider,reference,note,actor) VALUES(?,?,?,?,?)',
                    [$id,$r['wallet_provider'],$reference,'Verified ChaoPaoPay payout','ChaoPaoPay']);
                $fee=ChaoPaoPay::money($data['fee']);
                $gatewayFee=isset($data['gateway_fee'])?ChaoPaoPay::money($data['gateway_fee']):0;
                if ($fee+$gatewayFee>0) Db::run("INSERT INTO finance_expenses(request_key,amount_cents,category,reference,note,actor)
                    VALUES(?,?,'gateway_fee',?,'Verified payout merchant fee plus separate gateway fee','ChaoPaoPay')",
                    [md5('chaopao-out:'.$id),$fee+$gatewayFee,'chaopao-out:'.$id]);
                Db::run("UPDATE chaopaopay_payouts SET state='completed',transaction_id=?,fee_cents=?,gateway_fee_cents=?,checked_at=NOW(),completed_at=NOW(),error_code=NULL WHERE redeem_id=?",
                    [$reference,$fee,$gatewayFee,$id]);
                Db::run('UPDATE redeem_requests SET admin_note=? WHERE id=?',['Payment sent to wallet. Reference: '.$reference,$id]);
            } elseif (in_array($state,['failed','cancelled','refunded'],true)) {
                // Only authoritative terminal failure may release held win coins.
                Economy::move((int)$r['user_id'],(int)$r['coins'],'redeem_refund:'.$id);
                Db::run("UPDATE redeem_requests SET status='rejected',admin_note='Payout failed; coins refunded.',reviewed_at=NOW() WHERE id=?",[$id]);
                Db::run("UPDATE chaopaopay_payouts SET state='refunded',transaction_id=?,checked_at=NOW(),completed_at=NOW(),error_code=NULL WHERE redeem_id=?",[$data['transaction_id'],$id]);
            } else {
                Db::run('UPDATE chaopaopay_payouts SET state=?,transaction_id=?,checked_at=NOW(),error_code=NULL WHERE redeem_id=?',[$state,$data['transaction_id'],$id]);
            }
        });
    }

    public static function reconcile(int $id, ?callable $lookup=null): void
    {
        self::ensureTable();
        $p=self::metadata($id);
        if (!$p || in_array($p['state'],['queued','completed','refunded'],true)) return;
        Db::run('UPDATE chaopaopay_payouts SET checked_at=NOW() WHERE redeem_id=?',[$id]);
        $data=$lookup ? $lookup($p['order_id']) : ChaoPaoPay::payoutStatus($p['order_id']);
        self::applyVerified($id,$data);
    }

    public static function webhook(array $data, ?callable $lookup=null): array
    {
        $c=ChaoPaoPay::config();
        if (!ChaoPaoPay::verifySignature($data,(string)$c['secretKey']) || ($data['type']??'')!=='payout') {
            throw new ApiError(400,'invalid_signature','Invalid payout callback.');
        }
        self::ensureTable();
        $p=Db::one('SELECT redeem_id FROM chaopaopay_payouts WHERE order_id=?',[$data['trx_id']]);
        if (!$p) throw ApiError::notFound('Payout not found.');
        // A valid signature still needs independent status confirmation.
        $verify=$lookup ? $lookup($data['trx_id']) : ChaoPaoPay::payoutStatus($data['trx_id']);
        if (($verify['transaction_id']??null)!==$data['transaction_id']) throw ApiError::conflict('Payout reference mismatch.');
        self::applyVerified((int)$p['redeem_id'],$verify);
        return ['success'=>true];
    }

    public static function cancelQueued(int $id): void
    {
        Finance::setup();
        Db::transaction(static function()use($id):void {
            $r=Db::one('SELECT * FROM redeem_requests WHERE id=? FOR UPDATE',[$id]);
            $p=Db::one('SELECT * FROM chaopaopay_payouts WHERE redeem_id=? FOR UPDATE',[$id]);
            if (!$r || !$p || $r['status']!=='approved' || $p['state']!=='queued' || $p['sent_at']!==null) {
                throw ApiError::conflict('Only an unsent queued payout can be cancelled.');
            }
            Economy::move((int)$r['user_id'],(int)$r['coins'],'redeem_refund:'.$id);
            Db::run("UPDATE redeem_requests SET status='rejected',admin_note='Unsent payout cancelled; coins refunded.',reviewed_at=NOW() WHERE id=?",[$id]);
            Db::run("UPDATE chaopaopay_payouts SET state='refunded',completed_at=NOW() WHERE redeem_id=?",[$id]);
        });
    }

    public static function refreshForUser(int $userId): void
    {
        self::ensureTable();
        foreach (Db::all("SELECT p.redeem_id FROM chaopaopay_payouts p JOIN redeem_requests r ON r.id=p.redeem_id
            WHERE r.user_id=? AND p.state IN ('sending','pending','processing','uncertain')
            AND (p.checked_at IS NULL OR p.checked_at<DATE_SUB(NOW(),INTERVAL 30 SECOND)) LIMIT 1",[$userId]) as $p) {
            try {self::reconcile((int)$p['redeem_id']);}catch(\Throwable){}
        }
    }

    public static function runQueue(): void
    {
        Finance::setup();
        foreach (Db::all("SELECT redeem_id FROM chaopaopay_payouts WHERE state='queued' ORDER BY created_at LIMIT 10") as $p) self::dispatch((int)$p['redeem_id']);
        foreach (Db::all("SELECT redeem_id FROM chaopaopay_payouts WHERE state IN ('sending','pending','processing','uncertain')
            AND (checked_at IS NULL OR checked_at<DATE_SUB(NOW(),INTERVAL 30 SECOND)) LIMIT 10") as $p) {
            try {self::reconcile((int)$p['redeem_id']);}catch(\Throwable){}
        }
    }
}
