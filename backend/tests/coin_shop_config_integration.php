<?php
declare(strict_types=1);

// Run only against an empty, isolated local coin_shop_test database on port 3399.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) require dirname(__DIR__) . '/src/' . substr($class, 4) . '.php';
});

use App\CoinShop;
use App\Db;

if (getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3399' || getenv('DB_NAME') !== 'coin_shop_test') {
    throw new RuntimeException('Use the isolated local coin_shop_test database on port 3399.');
}
Db::run('CREATE TABLE IF NOT EXISTS settings (k VARCHAR(100) PRIMARY KEY, v LONGTEXT NOT NULL)');
if (Db::one('SELECT k FROM settings LIMIT 1') !== null) throw new RuntimeException('Fixture database must be empty.');
$cache = new ReflectionProperty(CoinShop::class, 'config');
function reloadPacks(): array {
    global $cache;
    $cache->setValue(null, null); // Simulate the next HTTP request.
    return CoinShop::config()['packs'];
}
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function ids(array $packs): array { return array_column($packs, 'id'); }

try {
    check(count(reloadPacks()) === 7, 'A new installation still receives default packs');
    $config = CoinShop::config();
    $config['packs'] = array_values(array_filter($config['packs'], static fn($p) => $p['id'] !== 'pack100'));
    CoinShop::save($config);
    check(!in_array('pack100', ids(reloadPacks()), true), 'Deleted standard pack stays deleted after a new request');
    check(!in_array('pack100', ids(CoinShop::publicPacks(1)), true), 'Web and APK public catalog excludes deleted pack');
    check(CoinShop::packById('pack100') === null && CoinShop::packForBdt(100) === null, 'Deleted pack cannot be resolved for a new deposit');

    $config = CoinShop::config();
    $config['packs'][] = ['id'=>'custom777','name'=>'Custom pack','coins'=>777,'discountPercent'=>7,'priceCoins'=>777,'active'=>true,'sort'=>-1];
    CoinShop::save($config);
    check(in_array('custom777', ids(reloadPacks()), true), 'Custom admin pack survives reload');
    check(CoinShop::publicPacks(1)[0]['id'] === 'custom777', 'Public catalog honors custom sort order');
    check(!in_array('pack100', ids(reloadPacks()), true), 'Saving another pack does not resurrect a deleted pack');

    CoinShop::save(['globalDiscountPercent'=>0,'packs'=>[]]);
    check(reloadPacks() === [], 'Deleting the final pack preserves an empty catalog');
    check(CoinShop::publicPacks(1) === [], 'Empty catalog stays empty in the public API');
    CoinShop::save(['globalDiscountPercent'=>5,'packs'=>[]]);
    check(reloadPacks() === [], 'Saving global settings does not repopulate deleted packs');

    $pack = CoinShop::DEFAULTS['packs'][3];
    CoinShop::save(['globalDiscountPercent'=>0,'packs'=>[$pack]]);
    check(ids(reloadPacks()) === ['pack500'], 'Adding a pack to an empty catalog adds only that pack');
    check(CoinShop::publicPacks(1)[0]['receiveCoins'] === 600, 'Existing deposit bonus calculation is preserved');
    $pack['active'] = false;
    CoinShop::save(['globalDiscountPercent'=>0,'packs'=>[$pack]]);
    check(count(reloadPacks()) === 1 && CoinShop::publicPacks(1) === [], 'Inactive pack stays saved and hidden from users');
} finally {
    Db::run("DELETE FROM settings WHERE k='coin_shop'");
}
