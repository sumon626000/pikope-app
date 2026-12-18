<?php
declare(strict_types=1);

// Coin pack bonus math (no database):
//   php tests/coin_shop_test.php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\CoinShop;

$passed = 0;
function check(bool $ok, string $what): void
{
    global $passed;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
    $passed++;
}

/** Same formula as CoinDeposit::creditCoinsForBdt when bdt = pack face value and coinPerBdt = 1. */
function depositCoinsForPack(array $pack, int $coinPerBdt = 1): int
{
    $base = (int) $pack['coins'] * max(1, $coinPerBdt);
    $discount = CoinShop::effectiveBonusPercent($pack);
    return $base + intdiv($base * $discount, 100);
}

$defaults = [
    100 => [5, 105],
    200 => [10, 220],
    300 => [15, 345],
    500 => [20, 600],
    1000 => [20, 1200],
    5000 => [20, 6000],
    10000 => [30, 13000],
];

foreach ($defaults as $coins => [$pct, $receive]) {
    $pack = ['id' => "pack$coins", 'coins' => $coins, 'discountPercent' => $pct, 'priceCoins' => $coins];
    check(CoinShop::effectiveBonusPercent($pack) === $pct, "effectiveBonusPercent pack $coins");
    check(CoinShop::receiveCoins($pack) === $receive, "receiveCoins $coins → $receive");
    check(depositCoinsForPack($pack) === $receive, "deposit credit $coins @ 1:1 BDT → $receive");
    check(CoinShop::receiveCoinsForCoinPurchase($pack) === $coins, "coin-priced buy $coins stays base (no deposit bonus)");
}

$free = ['id' => 'free', 'coins' => 50, 'discountPercent' => 0, 'priceCoins' => 0];
check(CoinShop::receiveCoinsForCoinPurchase($free) === CoinShop::receiveCoins($free), 'free pack uses receiveCoins');

$custom = ['id' => 'custom', 'coins' => 77, 'discountPercent' => 12, 'priceCoins' => 77];
check(CoinShop::effectiveBonusPercent($custom) === 12, 'custom pack uses its configured discountPercent');
check(CoinShop::receiveCoins($custom) === 77 + intdiv(77 * 12, 100), 'custom pack bonus from discountPercent');

$edited500 = ['id' => 'pack500', 'coins' => 500, 'discountPercent' => 10, 'priceCoins' => 500];
check(CoinShop::effectiveBonusPercent($edited500) === 10, 'admin-edited 500 pack keeps 10%');
check(CoinShop::receiveCoins($edited500) === 550, 'edited 500 pack credits 550 coins');

echo "OK - $passed coin shop checks passed\n";
