<?php
declare(strict_types=1);
namespace App {function curl_init(?string $url=null): never {throw new \RuntimeException('Network forbidden in Payme tests.');}}
namespace {
spl_autoload_register(static function(string $c):void{if(str_starts_with($c,'App\\'))require dirname(__DIR__).'/src/'.substr($c,4).'.php';});
use App\Payme;use App\ApiError;
function check(bool $v,string $name):void {if(!$v)throw new RuntimeException($name);echo "PASS $name\n";}
function rejects(callable $f,string $name):void{try{$f();}catch(ApiError){check(true,$name);return;}throw new RuntimeException($name);}
$fields=['z'=>'','b'=>'0','a'=>false,'status'=>true,'sign'=>'ignored'];
$expected=strtoupper(md5('a=false&b=0&status=true&key=fixture'));
check(Payme::sign($fields,'fixture')===$expected,'ASCII order, booleans, zero, empty and sign exclusion');
check(Payme::verify($fields,$expected,'fixture'),'Signature roundtrip');
check(!Payme::verify(array_replace($fields,['amount'=>'500']),$expected,'fixture'),'Additional dynamic field invalidates signature');
check(!Payme::verify($fields,$expected,'other'),'Wrong secret rejected');
check(Payme::money('500.000000')===50000 && Payme::money('6.580000')===658,'Six-decimal BDT money parsed exactly');
foreach(['-1','1e3','6.580001',null,'1.0000000'] as $v)rejects(static fn()=>Payme::money($v),'Malformed/fractional-cent amount rejected');
$row=['order_id'=>'PM-FIXTURE','method_code'=>101,'bdt_amount'=>500,'transaction_id'=>'PLATFORM-1'];
$r=['order_no'=>'PM-FIXTURE','merchant_code'=>'MERCHANT','country_code'=>'BD','pay_type'=>'bkash','order_amount'=>'500.000000','origin_order_amount'=>'500.000000','plat_order_no'=>'PLATFORM-1','order_status'=>'success','mc_order_change_fee'=>'7.000000','mc_order_single_fee'=>'0.000000'];
Payme::validate($r,$row,'MERCHANT',true);check(true,'Exact BD completed payment accepted');
foreach(['order_no'=>'PM-OTHER','merchant_code'=>'OTHER','country_code'=>'PAK','pay_type'=>'nagad','order_amount'=>'499','origin_order_amount'=>'499','plat_order_no'=>'OTHER','order_status'=>'paying'] as $k=>$v)rejects(static fn()=>Payme::validate(array_replace($r,[$k=>$v]),$row,'MERCHANT',true),'Mismatch rejected: '.$k);
check(Payme::checkoutUrl('https://cashier.payme.com/pay/fixture','cashier.payme.com')==='https://cashier.payme.com/pay/fixture','Approved exact cashier host');
foreach(['http://cashier.payme.com/pay','https://cashier.payme.com.evil.example/pay','https://user@cashier.payme.com/pay','https://cashier.payme.com:8443/pay','javascript:alert(1)'] as $url)rejects(static fn()=>Payme::checkoutUrl($url,'cashier.payme.com'),'Unsafe cashier URL rejected');
if(getenv('DB_NAME')!=='payme_test'){echo "Unit checks complete; DB integration skipped.\n";exit;}
if(getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='3399')throw new RuntimeException('Isolated local DB required.');
use App\Db;use App\Finance;use App\ChaoPaoPay;
Db::pdo()->exec(file_get_contents(dirname(__DIR__).'/sql/schema.sql'));
if((int)Db::one('SELECT COUNT(*) n FROM users')['n'])throw new RuntimeException('Empty fixture DB required.');
Finance::setup();
Payme::save(['active'=>false,'merchantCode'=>'MERCHANT','secretKey'=>'fixture','bkashType'=>'bkash','nagadType'=>'nagad','cashierHosts'=>'cashier.payme.com']);
check(!Payme::active(),'Payme defaults inactive');
$config=Payme::config();$config['active']=true;Payme::save($config);check(Payme::active(),'Payme activation persisted');
check(App\CoinDeposit::publicConfig()['localPaymentMethods']===[101,102],'Only supported Payme deposit methods advertised');
Db::run("INSERT INTO users(display_name,phone,is_guest,is_bot,coins) VALUES('Payme fixture','8801700000000',0,0,50)");
Db::run("INSERT INTO chaopaopay_deposits(user_id,order_id,method_code,bdt_amount,coins,base_coins,bonus_coins,transaction_id) VALUES(1,'PM-FIXTURE',101,500,600,500,100,'PLATFORM-1')");
$settle=new ReflectionMethod(Payme::class,'settle');$settle->invoke(null,$r);$settle->invoke(null,$r);
check((int)Db::one('SELECT coins FROM users WHERE id=1')['coins']===650,'Duplicate verified settlement credits pack bonus once');
check((int)Db::one("SELECT COUNT(*) n FROM wallet_tx WHERE reason='chaopao:1'")['n']===1,'One wallet ledger entry');
check((int)Db::one('SELECT amount_cents FROM finance_expenses')['amount_cents']===700,'Payme fee recorded separately');
check((int)Db::one('SELECT redeemable_coins FROM users WHERE id=1')['redeemable_coins']===0,'Deposit is playable, not redeemable');
rejects(static fn()=>ChaoPaoPay::validateCompleted(['type'=>'payin'],$row),'ChaoPaoPay cannot settle a Payme order');
$config['active']=false;Payme::save($config);Payme::finish(1,1);check(true,'Old paid Payme order works after switching gateway off');
rejects(static fn()=>Payme::finish(2,1),'Other user cannot finish order');
rejects(static fn()=>Payme::webhook(['sign'=>'FORGED','transdata'=>$r]),'Forged webhook rejected');
echo "Payme tests passed; no network or money transfers occurred.\n";
}
