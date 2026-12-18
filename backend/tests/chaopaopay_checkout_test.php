<?php
declare(strict_types=1);

// Checkout validation only: no database, network or payment orders.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) require dirname(__DIR__) . '/src/' . substr($class, 4) . '.php';
});
use App\ChaoPaoPay;
use App\ApiError;

$passed=0;
function check(bool $ok,string $label):void {
    global $passed;
    if (!$ok) throw new RuntimeException($label);
    $passed++;
    echo "PASS $label\n";
}
$data=['transaction_id'=>'TRX-FIXTURE','trx_id'=>'PIKO-FIXTURE','currency'=>'BDT','amount'=>500,
    'payment_url'=>'https://pay.fstqbs4qvv.com/cash?order=fixture'];
foreach (['https://pay.fstqbs4qvv.com/cash?order=fixture','https://cashier.s999-ban.com/pay/fixture','https://payment.googlolonline.com/pay/fixture','https://gateway.chaopaopay.dev/pay/fixture','https://chaopaopay.com/pay/fixture'] as $url) {
    $fixture=array_replace($data,['payment_url'=>$url]);
    check(ChaoPaoPay::validateCheckout($fixture,'PIKO-FIXTURE',500)===$url,'Verified checkout host accepted');
}
foreach ([
    ['payment_url'=>'http://pay.fstqbs4qvv.com/cash'],
    ['payment_url'=>'https://pay.fstqbs4qvv.com.attacker.example/cash'],
    ['payment_url'=>'https://attacker.example/cash'],
    ['payment_url'=>'https://other.fstqbs4qvv.com/cash'],
    ['payment_url'=>'https://payment.googlolonline.com.attacker.example/pay'],
    ['payment_url'=>'https://other.googlolonline.com/pay'],
    ['payment_url'=>'https://cashier.s999-ban.com.attacker.example/pay'],
    ['payment_url'=>'https://other.s999-ban.com/pay'],
    ['payment_url'=>'https://127.0.0.1/cash'],
    ['payment_url'=>'https://user:password@pay.fstqbs4qvv.com/cash'],
    ['payment_url'=>'https://pay.fstqbs4qvv.com:8443/cash'],
    ['payment_url'=>'javascript:alert(1)'],
    ['payment_url'=>null],
    ['transaction_id'=>''],
    ['trx_id'=>'OTHER-ORDER'],
    ['currency'=>'USD'],
    ['amount'=>499],
] as $changes) {
    try {
        ChaoPaoPay::validateCheckout(array_replace($data,$changes),'PIKO-FIXTURE',500);
    } catch (ApiError) {
        check(true,'Invalid checkout rejected: '.array_key_first($changes));
        continue;
    }
    throw new RuntimeException('Invalid checkout accepted');
}
echo "OK - $passed checkout checks passed\n";
