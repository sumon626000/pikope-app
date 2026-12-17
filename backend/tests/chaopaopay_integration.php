<?php
declare(strict_types=1);
spl_autoload_register(static function(string $class):void {
    if (str_starts_with($class,'App\\')) require dirname(__DIR__).'/src/'.substr($class,4).'.php';
});
use App\ChaoPaoPay as Gateway;
use App\Db;
use App\Finance;
use App\ApiError;
if (getenv('DB_NAME')!=='chaopao_test' || getenv('DB_PORT')!=='3399' || getenv('DB_HOST')!=='127.0.0.1') throw new RuntimeException('Isolated local chaopao_test on port 3399 required.');
function check(bool $ok,string $name):void {if(!$ok)throw new RuntimeException($name);echo "PASS $name\n";}
function rejects(callable $fn,string $name):void {try{$fn();}catch(ApiError){check(true,$name);return;}throw new RuntimeException($name);}
$pdo=Db::pdo();
$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/schema.sql'));
if((int)Db::one('SELECT COUNT(*) AS n FROM users')['n']!==0)throw new RuntimeException('Use empty fixture database.');
Finance::setup();
$payload=['transaction_id'=>'TRX-TEST-1','trx_id'=>'PIKO-TEST-1','type'=>'payin','currency'=>'BDT','status'=>'completed',
    'amount'=>100,'paid_amount'=>100,'fee'=>7,'net_amount'=>93,'gateway_trx_id'=>'GATE-1','gateway_payment_trx_id'=>'PAID-1','signature_version'=>2];
// Independent construction of the provider-documented canonical JSON.
$canonical='["TRX-TEST-1","PIKO-TEST-1","payin","BDT","completed","100.00","100.00","7.00","93.00","GATE-1","PAID-1"]';
$payload['signature_v2']=hash_hmac('sha256',$canonical,'fixture-secret');
check(Gateway::verifySignature($payload,'fixture-secret'),'Provider canonical signature accepted');
foreach(['transaction_id','trx_id','type','currency','status','amount','paid_amount','fee','net_amount','gateway_trx_id','gateway_payment_trx_id'] as $key){
 $bad=$payload;$bad[$key]=is_numeric($bad[$key])?$bad[$key]+1:$bad[$key].'-tampered';
 check(!Gateway::verifySignature($bad,'fixture-secret'),"Tampered $key rejected");
}
check(!Gateway::verifySignature($payload,'wrong-secret'),'Wrong secret rejected');
$bad=$payload;unset($bad['signature_v2']);check(!Gateway::verifySignature($bad,'fixture-secret'),'Legacy unsigned callback rejected');
$bad=$payload;unset($bad['paid_amount']);check(!Gateway::verifySignature($bad,'fixture-secret'),'Missing financial field rejected');
check(Gateway::money('100.01')===10001 && Gateway::money(7)===700,'Money uses exact integer cents');
foreach(['-1','1.001','1e3','',null] as $money)rejects(static fn()=>Gateway::money($money),'Invalid money rejected');
Db::run("INSERT INTO users(display_name,phone,is_guest,is_bot,coins) VALUES('Gateway fixture','8801700000000',0,0,50),('Other fixture','8801700000001',0,0,0)");
Db::run("INSERT INTO chaopaopay_deposits(user_id,order_id,method_code,bdt_amount,coins,base_coins,bonus_coins,transaction_id) VALUES(1,'PIKO-TEST-1',101,100,105,100,5,'TRX-TEST-1')");
$row=Db::one('SELECT * FROM chaopaopay_deposits WHERE id=1');
Gateway::validateCompleted($payload,$row);check(true,'Exact completed payment accepted');
foreach(['trx_id'=>'different','transaction_id'=>'different','type'=>'payout','currency'=>'USD','status'=>'pending','amount'=>99,'paid_amount'=>99,'fee'=>8] as $key=>$value){
 $bad=$payload;$bad[$key]=$value;rejects(static fn()=>Gateway::validateCompleted($bad,$row),"Mismatch $key rejected");
}
rejects(static fn()=>Gateway::finish(2,1),'Other user cannot finish payment');
$settle=new ReflectionMethod(Gateway::class,'settle');
$settle->invoke(null,$payload);
$settle->invoke(null,$payload);
check((int)Db::one('SELECT coins FROM users WHERE id=1')['coins']===155,'Repeated callback credits full purchase plus bonus once');
check((int)Db::one("SELECT COUNT(*) AS n FROM wallet_tx WHERE reason='chaopao:1'")['n']===1,'Exactly one ledger credit');
check((int)Db::one('SELECT redeemable_coins FROM users WHERE id=1')['redeemable_coins']===0,'Deposit stays playable, not redeemable');
check((int)Db::one("SELECT COUNT(*) AS n FROM finance_expenses WHERE reference='chaopao:1'")['n']===1,'Gateway fee recorded once');
check((int)Db::one("SELECT amount_cents FROM finance_expenses WHERE reference='chaopao:1'")['amount_cents']===700,'Actual merchant fee is 7 BDT');
$summary=Finance::summary(Finance::range(Finance::period([])));
check((int)$summary['deposits']['bdt']===100 && (int)$summary['deposits']['coins']===105,'Finance includes real verified payment and bonus');
check((int)$summary['expenses']['fees']===700,'Finance subtracts actual fee once');
check(Finance::reconciliation()===[],'Gateway ledger reconciles');
$again=Gateway::finish(1,1);check($again['user']['coins']===155,'Already credited payment finishes without gateway network request');
Db::run("INSERT INTO chaopaopay_deposits(user_id,order_id,method_code,bdt_amount,coins,base_coins,bonus_coins,transaction_id) VALUES(1,'PIKO-TEST-2',102,100,100,100,0,'TRX-TEST-2')");
Db::run("INSERT INTO finance_expenses(request_key,amount_cents,category,reference,note,actor) VALUES(?,700,'gateway_fee','fixture-conflict','fixture','fixture')",[md5('chaopao:2')]);
$second=$payload;$second['trx_id']='PIKO-TEST-2';$second['transaction_id']='TRX-TEST-2';
try{$settle->invoke(null,$second);throw new RuntimeException('Expected constraint failure');}catch(PDOException){}
check((int)Db::one('SELECT coins FROM users WHERE id=1')['coins']===155,'Failed settlement rolls back coin balance');
check((int)Db::one('SELECT credited FROM chaopaopay_deposits WHERE id=2')['credited']===0,'Failed settlement leaves order uncredited');
check((int)Db::one("SELECT COUNT(*) AS n FROM wallet_tx WHERE reason='chaopao:2'")['n']===0,'Failed settlement leaves no partial wallet ledger');
echo "ChaoPaoPay integration tests passed.\n";
