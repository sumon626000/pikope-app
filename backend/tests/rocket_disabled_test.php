<?php
declare(strict_types=1);
namespace App {function curl_init(?string $url=null): never {throw new \RuntimeException('Network forbidden.');}}
namespace {
spl_autoload_register(static function(string $c):void{if(str_starts_with($c,'App\\'))require dirname(__DIR__).'/src/'.substr($c,4).'.php';});
use App\{Db,Finance,Redeem,CoinDeposit,ChaoPaoPay,ChaoPaoPayout,ApiError};
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);echo "PASS $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(ApiError){check(true,$label);return;}throw new RuntimeException($label);}
rejects(static fn()=>ChaoPaoPay::start(1,500,103,null,1),'Rocket online checkout rejected before DB/provider access');
if(getenv('DB_NAME')!=='rocket_off_test'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='3399')throw new RuntimeException('Isolated rocket_off_test DB required.');
Db::pdo()->exec(file_get_contents(dirname(__DIR__).'/sql/schema.sql'));
if((int)Db::one('SELECT COUNT(*) n FROM users')['n'])throw new RuntimeException('Empty fixture DB required.');
Finance::setup();
CoinDeposit::save(array_replace(CoinDeposit::DEFAULTS,['enabled'=>true,'bkashNumber'=>'01700000000','rocketNumber'=>'01800000000']));
$cfg=CoinDeposit::publicConfig();check($cfg['localPaymentMethods']===[101,102] && array_column($cfg['agents'],'id')===['bkash'],'Rocket hidden from gateway and manual deposit options');
check(array_column(Redeem::publicConfig()['providers'],'id')===['bkash','nagad'],'Rocket hidden from redeem options');
rejects(static fn()=>CoinDeposit::create(1,'rocket',500,'FIXTURE','01700000000'),'Direct Rocket manual deposit blocked');
rejects(static fn()=>Redeem::create(1,500,'rocket','01700000000'),'Direct Rocket redeem blocked');
Db::run("INSERT INTO users(display_name,phone,is_guest,is_bot,coins,redeemable_coins) VALUES('Rocket fixture','8801700000000',0,0,500,500)");
Db::run("INSERT INTO redeem_requests(user_id,coins,bdt_amount,wallet_provider,wallet_number,status) VALUES(1,500,500,'rocket','1700000000','pending')");
rejects(static fn()=>Redeem::approve(1),'Old pending Rocket request cannot be approved');
Db::run("UPDATE redeem_requests SET status='approved' WHERE id=1");
ChaoPaoPay::save(['enabled'=>false,'merchantId'=>'fixture','apiKey'=>'fixture','secretKey'=>'fixture']);
Redeem::save(array_replace(Redeem::DEFAULTS,['autoPayoutEnabled'=>true]));
ChaoPaoPayout::queue(1);$called=false;
ChaoPaoPayout::dispatch(1,static function()use(&$called){$called=true;throw new RuntimeException('Must not contact provider');});
$p=ChaoPaoPayout::metadata(1);check(!$called && $p['state']==='queued' && $p['sent_at']===null && $p['error_code']==='wallet_disabled','Queued Rocket payout stays unsent without provider calls');
check((int)Db::one('SELECT coins FROM users WHERE id=1')['coins']===500 && (int)Db::one('SELECT COUNT(*) n FROM wallet_tx')['n']===0,'Disabling Rocket does not mutate balances/history');
echo "Rocket disabled checks passed; no network or real money used.\n";
}
