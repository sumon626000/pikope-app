<?php
declare(strict_types=1);
namespace App {
    // Guarantee that these financial tests cannot reach any live gateway.
    function curl_init(?string $url=null): never { throw new \RuntimeException('Network forbidden in payout fixtures.'); }
}
namespace {
spl_autoload_register(static function(string $class):void {
    if (str_starts_with($class,'App\\')) require dirname(__DIR__).'/src/'.substr($class,4).'.php';
});
use App\Db;
use App\Redeem;
use App\ChaoPaoPay as Gateway;
use App\ChaoPaoPayout as Payout;
use App\Finance;
use App\ApiError;
if (getenv('DB_NAME')!=='payout_test' || getenv('DB_PORT')!=='3399' || getenv('DB_HOST')!=='127.0.0.1') throw new RuntimeException('Isolated local payout_test on port 3399 required.');
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function rejects(callable $fn,string $label):void {try{$fn();}catch(ApiError){check(true,$label);return;}throw new RuntimeException($label);}
function transport(string $action,array $body):array {
    if($action==='balance')return ['can_payout'=>true,'available_balance'=>1000000];
    Db::run('INSERT INTO payout_test_sends(order_id,calls) VALUES(?,1) ON DUPLICATE KEY UPDATE calls=calls+1',[$body['trx_id']]);
    usleep(100000);
    return ['trx_id'=>$body['trx_id'],'transaction_id'=>'TEST-'.substr(md5($body['trx_id']),0,24),'currency'=>'BDT','amount'=>$body['amount'],'status'=>'pending'];
}
if (isset($argv[1]) && str_starts_with($argv[1],'--dispatch-only=')) {
    Payout::dispatch((int)substr($argv[1],16),'transport');exit;
}
$pdo=Db::pdo();
$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/schema.sql'));
if((int)Db::one('SELECT COUNT(*) AS n FROM users')['n']!==0)throw new RuntimeException('Use an empty fixture database.');
Finance::setup();
Db::run('CREATE TABLE payout_test_sends(order_id VARCHAR(64) PRIMARY KEY,calls INT NOT NULL)');
Db::run("INSERT INTO settings(k,v) VALUES('push',?)",[json_encode(['enabled'=>false])]);
Gateway::save(['enabled'=>false,'merchantId'=>'fixture-merchant','apiKey'=>'fixture-api','secretKey'=>'fixture-secret']);
function config(bool $enabled=true,int $limit=1000):void {
    Redeem::save(['enabled'=>true,'minCoins'=>100,'maxCoins'=>10000,'maxPendingPerUser'=>10,'coinPerBdt'=>125,
        'autoPayoutEnabled'=>$enabled,'autoPayoutLimit'=>$limit]);
}
function user(int $main=10000,int $win=10000):int {
    Db::run("INSERT INTO users(display_name,is_guest,is_bot,coins,redeemable_coins) VALUES('Payout fixture',0,0,?,?)",[$main,$win]);
    return Db::lastId();
}
function create(int $uid,int $amount=500,string $key='fixture-key-000001',?callable $send=null):array {
    return Redeem::create($uid,$amount,'bkash','01700000000',$key,$send??'transport');
}
function balance(int $uid):array {return Db::one('SELECT coins,redeemable_coins FROM users WHERE id=?',[$uid]);}
function payload(int $id,string $status='completed',int $fee=0,int $gatewayFee=0):array {
    $r=Db::one('SELECT * FROM redeem_requests WHERE id=?',[$id]);$p=Payout::metadata($id);
    $d=['transaction_id'=>$p['transaction_id']??'TEST-'.substr(md5($p['order_id']),0,24),'trx_id'=>$p['order_id'],'type'=>'payout','currency'=>'BDT',
        'amount'=>(int)$r['bdt_amount'],'paid_amount'=>$status==='completed'?(int)$r['bdt_amount']:null,'fee'=>$fee,
        'net_amount'=>(int)$r['bdt_amount'],'gateway_trx_id'=>'PROVIDER-FIXTURE','gateway_payment_trx_id'=>'WALLET-FIXTURE',
        'signature_version'=>2,'status'=>$status,'gateway_fee'=>$gatewayFee];
    $d['signature_v2']=hash_hmac('sha256',json_encode(Gateway::signedFields($d),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),'fixture-secret');
    return $d;
}
function sync(int $id,array $data):void {Payout::reconcile($id,static fn($order)=>$data);}

check(Redeem::config()['autoPayoutEnabled']===false,'Automatic payout defaults off');
config();check(Redeem::config()['coinPerBdt']===1,'1 Piko remains exactly 1 BDT');
check(Payout::automatic(1000,Redeem::config()) && !Payout::automatic(1001,Redeem::config()),'Limit boundary includes 1000 and holds 1001 for review');
$uid=user();$r=create($uid);$id=$r['request']['id'];
check($r['request']['status']==='processing' && !$r['request']['canCancel'],'Auto redeem shows processing and cannot be cancelled');
check(balance($uid)===['coins'=>9500,'redeemable_coins'=>9500],'Redeem holds exactly 500 main and win coins');
$again=create($uid);check($again['request']['id']===$id && balance($uid)['coins']===9500,'Same request key does not create a second debit');
rejects(static fn()=>create($uid,600),'A reused key cannot alter the amount');
Payout::dispatch($id,'transport');
check((int)Db::one('SELECT SUM(calls) AS n FROM payout_test_sends')['n']===1,'Duplicate dispatch submits only once');
rejects(static fn()=>Redeem::cancelByUser($uid,$id),'User cannot cancel a submitted payout');
rejects(static fn()=>Redeem::reject($id,'No'),'Admin cannot reject and refund a submitted payout');
rejects(static fn()=>Finance::markPaid($id,'MANUAL-REF','test'),'Manual payment cannot overlap a gateway payout');
$done=payload($id,'completed',5,2);
$callback=$done;$callback['gateway_fee']=999999;
Payout::webhook($callback,static fn($order)=>$done);
Payout::webhook($done,static fn($order)=>$done);
check(Payout::metadata($id)['state']==='completed','Signed callback plus merchant status completes payout');
check((int)Db::one('SELECT COUNT(*) AS n FROM finance_payouts WHERE redeem_id=?',[$id])['n']===1,'Repeated callback records only one paid payout');
check((int)Db::one('SELECT amount_cents FROM finance_expenses WHERE reference=?',['chaopao-out:'.$id])['amount_cents']===700,'Merchant and separate gateway fees recorded once');
check(balance($uid)['coins']===9500,'Completion does not debit the player twice');
sync($id,payload($id,'pending'));
check(Payout::metadata($id)['state']==='completed','Late pending callback cannot downgrade paid payout');
$bad=$done;$bad['amount']=501;
rejects(static fn()=>Payout::webhook($bad,static fn($order)=>$done),'Tampered payout signature rejected');
check(Redeem::publicRow(Db::one('SELECT * FROM redeem_requests WHERE id=?',[$id]))['status']==='paid','Web and APK receive a paid status');

$boundary=create(user(),1000,'fixture-boundary-001');
check($boundary['request']['status']==='processing','Exact automatic threshold is dispatched');
$big=create(user(),1001,'fixture-large-0001');$bid=$big['request']['id'];
check($big['request']['status']==='pending' && Payout::metadata($bid)===null,'Above-limit request remains pending without a gateway order');
Redeem::approve($bid,'Reviewed','transport');
check(Payout::metadata($bid)['state']==='pending','Admin approval dispatches an above-limit payout');

$fid=create(user(),500,'fixture-failure-0001')['request']['id'];$fr=Db::one('SELECT user_id FROM redeem_requests WHERE id=?',[$fid]);
$failure=payload($fid,'failed');sync($fid,$failure);sync($fid,$failure);
check(balance((int)$fr['user_id'])===['coins'=>10000,'redeemable_coins'=>10000],'Verified failed payout refunds main and win balances exactly once');
check((int)Db::one('SELECT COUNT(*) AS n FROM wallet_tx WHERE reason=?',['redeem_refund:'.$fid])['n']===1,'Only one refund ledger entry');
rejects(static fn()=>Payout::cancelQueued($fid),'A finished refund cannot be repeated');

$partial=create(user(),500,'fixture-partial-001')['request']['id'];$pbad=payload($partial,'failed');$pbad['paid_amount']=100;
rejects(static fn()=>sync($partial,$pbad),'Partially paid failure keeps coins held for provider review');
$claim=payload($partial);$notYet=payload($partial,'pending');
Payout::webhook($claim,static fn($order)=>$notYet);
check(Payout::metadata($partial)['state']==='pending' && Db::one('SELECT redeem_id FROM finance_payouts WHERE redeem_id=?',[$partial])===null,'Even a signed completed callback must pass independent status verification');
foreach(['trx_id'=>'WRONG','currency'=>'USD','type'=>'payin','amount'=>499,'transaction_id'=>'WRONG','paid_amount'=>499,'net_amount'=>499] as $key=>$value) {
    $m=payload($partial);$m[$key]=$value;
    rejects(static fn()=>sync($partial,$m),'Mismatched payout rejected: '.$key);
}

$tuid=user();$timed=create($tuid,500,'fixture-timeout-0001',static function($action,$body){if($action==='balance')return transport($action,$body);throw new RuntimeException('simulated timeout after acceptance');});$tid=$timed['request']['id'];
check(Payout::metadata($tid)['state']==='uncertain' && balance($tuid)['coins']===9500,'Ambiguous timeout holds coins without refund');
$retry=create($tuid,500,'fixture-timeout-0001',static function(){throw new RuntimeException('Must not resend');});
check($retry['request']['id']===$tid && Payout::metadata($tid)['state']==='uncertain','Retry after timeout never sends another payout');
sync($tid,payload($tid));check(Payout::metadata($tid)['state']==='completed','A timed-out accepted payout can be reconciled later');

$queued=create(user(),500,'fixture-lowfunds-001',static fn($action,$body)=>['can_payout'=>false,'available_balance'=>0]);$qid=$queued['request']['id'];
check(Payout::metadata($qid)['state']==='queued' && Payout::metadata($qid)['sent_at']===null,'Insufficient merchant balance never submits a transfer');
Payout::cancelQueued($qid);check(Payout::metadata($qid)['state']==='refunded','Admin can safely cancel and refund an unsent queue item');

$collision=create(user(),500,'fixture-rollback-001')['request']['id'];
Db::run("INSERT INTO finance_expenses(request_key,amount_cents,category,reference,note,actor) VALUES(?,1,'gateway_fee','fixture','fixture','fixture')",[md5('chaopao-out:'.$collision)]);
try{sync($collision,payload($collision,'completed',1));throw new RuntimeException('Expected ledger failure');}catch(PDOException){}
check(Payout::metadata($collision)['state']==='pending' && Db::one('SELECT redeem_id FROM finance_payouts WHERE redeem_id=?',[$collision])===null,'Ledger failure rolls back paid status and fee recording together');

$concurrent=create(user(),500,'fixture-concurrent-1',static fn($action,$body)=>['can_payout'=>false,'available_balance'=>0])['request']['id'];
$processes=[];
for($i=0;$i<2;$i++){
    $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--dispatch-only='.$concurrent],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start concurrent fixture');
    fclose($pipes[0]);$processes[]=[$process,$pipes];
}
foreach($processes as [$process,$pipes]){stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($process)!==0)throw new RuntimeException('Concurrent fixture failed: '.$err);}
$order=Payout::metadata($concurrent)['order_id'];
check((int)Db::one('SELECT calls FROM payout_test_sends WHERE order_id=?',[$order])['calls']===1,'Two concurrent workers still submit only one transfer');

config(false);$manual=create(user(),500,'fixture-manual-001');
check($manual['request']['status']==='pending' && Payout::metadata($manual['request']['id'])===null,'Disabling automation retains manual review');
Redeem::cancelByUser((int)$manual['user']['id'],$manual['request']['id']);
check(balance((int)$manual['user']['id'])['coins']===10000,'Manual cancellation still refunds correctly');
rejects(static fn()=>create(user(10000,0)),'Main deposit balance cannot be redeemed');
config(true,0);check(!Payout::automatic(500,Redeem::config()),'Zero limit sends every new request to review');
echo "Automatic payout integration tests passed; no network or money transfers occurred.\n";
}
