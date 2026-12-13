<?php
declare(strict_types=1);

// Run only against an isolated local database named finance_test.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) require dirname(__DIR__) . '/src/' . substr($class, 4) . '.php';
});
use App\Db;
use App\Finance;
use App\AdminAuth;
use App\AdminAudit;
use App\ApiError;

if (getenv('DB_NAME') !== 'finance_test' || getenv('DB_PORT') !== '3399' || getenv('DB_HOST') !== '127.0.0.1') {
    throw new RuntimeException('Use an isolated local finance_test database on port 3399.');
}
function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label
";
}
function rejects(callable $action, string $label): void {
    try { $action(); } catch (ApiError) { check(true,$label); return; }
    throw new RuntimeException($label);
}
$pdo = Db::pdo();
$pdo->exec(file_get_contents(dirname(__DIR__) . '/sql/schema.sql'));
if ((int) Db::one('SELECT COUNT(*) AS n FROM users')['n'] > 0) throw new RuntimeException('Fixture database must be empty.');
Finance::setup();
check(AdminAuth::verify('owner','fixture-owner-password'),'Owner login retained');
$period = Finance::period([]);
$range = Finance::range($period);
$from = $range['from'];
$to = $range['to'];
$end = (new DateTimeImmutable($to))->modify('-1 second')->format('Y-m-d H:i:s');
Db::run("INSERT INTO users (display_name,is_bot,is_guest,coins,redeemable_coins) VALUES ('Finance fixture',0,0,1000,300),('Bot fixture',1,1,9000,0)");
$uid = 1;
function credit(int $uid, int $amount, string $reason, string $date): void {
    Db::run("INSERT INTO wallet_tx (user_id,currency,amount,balance_after,reason,created_at) VALUES (?,'coins',?,1000,?,?)",[$uid,$amount,$reason,$date]);
}
foreach ([[$from,100,'approved'],[$end,200,'approved'],[$to,999,'approved'],[$from,800,'pending'],[$from,900,'rejected']] as $i=>$entry) {
    Db::run("INSERT INTO coin_deposit_requests (user_id,provider,payer_number,trx_id,bdt_amount,coins,status,reviewed_at) VALUES (1,'bkash','01700000000',?,?,?,?,?)",
        ['FIX'.$i,$entry[1],$entry[1],$entry[2],$entry[0]]);
    if ($entry[2] === 'approved') credit(1,$entry[1],'deposit:'.Db::lastId(),$entry[0]);
}
Db::run("INSERT INTO zinipay_deposits (user_id,bdt_amount,coins,credited,bonus_coins,completed_at) VALUES (1,50,55,1,5,?)",[$from]);
credit(1,55,'zinipay:'.Db::lastId(),$from);
Db::run("INSERT INTO nowpayments_deposits (user_id,bdt_amount,coins,credited,bonus_coins,completed_at) VALUES (1,80,88,1,8,?)",[$from]);
credit(1,88,'nowpay:'.Db::lastId(),$from);
Db::run("INSERT INTO coin_deposit_requests (user_id,provider,payer_number,trx_id,bdt_amount,coins,status,reviewed_at) VALUES (2,'bkash','01700000000','BOT',500,500,'approved',?)",[$from]);
credit(2,500,'deposit:'.Db::lastId(),$from);
credit(1,20,'welcome',$from);
credit(1,10,'daily_bonus',$from);
credit(1,30,'admin:support',$from);
credit(1,40,'admin:redeemable:support',$from);
credit(1,100,'redeem_refund:99',$from);
credit(1,200,'transfer_in:99',$from);
foreach (['approved','approved','pending','rejected','cancelled'] as $status) {
    Db::run("INSERT INTO redeem_requests (user_id,coins,bdt_amount,wallet_provider,wallet_number,status,created_at) VALUES (1,20,20,'bkash','01700000000',?,?)",[$status,$from]);
}
Finance::markPaid(1,'PAID-1','fixture');
Finance::markPaid(1,'PAID-1','fixture');
check((int) Db::one('SELECT COUNT(*) AS n FROM finance_payouts')['n']===1,'Paid retry records exactly once');
rejects(static fn()=>Finance::markPaid(2,'PAID-1','duplicate'),'Duplicate payment reference rejected');
rejects(static fn()=>Finance::markPaid(3,'PAID-3','pending'),'Pending redeem cannot be paid');
Finance::addExpense('1.25','gateway_fee','FEE-1','fixture',str_repeat('a',32));
Finance::addExpense('1.25','gateway_fee','FEE-1','fixture',str_repeat('a',32));
check((int) Db::one('SELECT COUNT(*) AS n FROM finance_expenses')['n']===1,'Expense retry records once');
Finance::addExpense('2.50','expense','COST-2','fixture',str_repeat('b',32));
Finance::voidExpense((int) Db::one("SELECT id FROM finance_expenses WHERE reference='COST-2'")['id'],'fixture correction');
$summary = Finance::summary($range);
check((int) $summary['deposits']['bdt']===350,'Confirmed BDT deposits include both inclusive dates and exclude pending/rejected/bots/next day');
check((int) $summary['deposits']['crypto_bdt']===80,'Crypto equivalent reported separately');
check((int) $summary['deposits']['coins']===443,'Deposit coin credits include pack bonus exactly once');
check((int) $summary['deposits']['deposit_bonus']===13,'Pack bonuses broken out without double counting');
check((int) $summary['paid']['bdt']===20,'Only explicitly paid redeems count as outflow');
check((int) $summary['expenses']['fees']===125 && (int) $summary['expenses']['costs']===0,'Decimal fee accurate and voided expense excluded');
$pending = array_column($summary['outstanding'],null,'status');
check((int) $pending['pending']['bdt']===20 && (int) $pending['approved']['bdt']===20,'Current unpaid pending and approved balances distinguished');
check((int) $summary['balances']['main']===1000 && (int) $summary['balances']['redeemable']===300,'Bot balances excluded, redeemable is separate subset');
$bonuses = array_column($summary['bonuses'],'coins','category');
check((int) $bonuses['daily_bonus']===10 && (int) $bonuses['welcome']===20 && count($bonuses)===4,'Bonus/admin credit categories exclude transfers and refunds');
check(count(Finance::rows('deposits',$range))===4,'Deposit drilldown agrees with totals');
check(Finance::reconciliation()===[],'Consistent deposits reconcile');
credit(1,100,'deposit:1',$from);
check(count(Finance::reconciliation())===1,'Duplicate wallet credit flagged by reconciliation');
$daily = Finance::daily($range);
check(array_sum(array_column($daily,'deposit_bdt'))===350,'Daily sums match dashboard');
check(Finance::localTime($from,$range['offset'])===$period['from'].' 00:00:00','Bangladesh date boundary converts correctly');
AdminAuth::savePartner('partner2','fixture-partner-password');
check(AdminAuth::verify('partner2','fixture-partner-password'),'Partner login');
check(!AdminAuth::isOwner(),'Partner is not owner');
rejects(static fn()=>AdminAuth::savePartner('third','fixture-third-password'),'Partner cannot manage credentials');
$_POST=['amount'=>'1.25','password'=>'must-not-log','note'=>'fixture'];
AdminAudit::start('/admin/finance/expense');
AdminAudit::finish(true);
$audit=Db::one('SELECT * FROM admin_audit_log ORDER BY id DESC LIMIT 1');
check($audit['actor']==='partner2' && $audit['outcome']==='succeeded' && !str_contains($audit['details'],'must-not-log'),'Audit records actor and outcome without password');
check(AdminAuth::verify('owner','fixture-owner-password'),'Owner can return');
AdminAuth::savePartner('partner2','',true);
check(!AdminAuth::verify('partner2','fixture-partner-password'),'Revoked partner cannot log in');
check(Finance::cents('0.01')===1 && Finance::cents('100.99')===10099,'Exact money parsing');
rejects(static fn()=>Finance::cents('-1'),'Negative expenses rejected');
rejects(static fn()=>Finance::period(['period'=>'custom','from'=>'2026-02-30','to'=>'2026-03-01']),'Invalid dates rejected');
check(str_starts_with(Finance::csvCell('=HYPERLINK("x")'),"'"),'CSV formula injection neutralized');
echo "Finance MySQL integration tests passed.
";
