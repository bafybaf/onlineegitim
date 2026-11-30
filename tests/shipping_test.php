<?php
// Çalıştırma: php -d zend.assertions=1 tests/shipping_test.php  (DB gerekmez; yalnızca saf hesaplama fonksiyonları)
// zend.assertions=-1 olan php.ini'lerde assert() hiç çalışmaz; -d bayrağı bu yüzden gerekli.
declare(strict_types=1);
ini_set('zend.assertions', '1');
ini_set('assert.exception', '1');
require __DIR__ . '/../lib/shipping.php';

$cfg = shipping_normalize([
    'rates' => [['desi' => '1', 'price' => '49'], ['desi' => '3', 'price' => '62']],
    'extra_per_desi' => '8',
    'default_desi' => '1',
    'free_limit' => '500',
]);

// Ondalık: virgül ve nokta
assert(shipping_parse_decimal('1,5') === 1.5);
assert(shipping_parse_decimal('2.25') === 2.25);
assert(shipping_parse_decimal('abc') === 0.0);
assert(shipping_parse_decimal(null) === 0.0);

// normalize: aynı desinin sonuncusu kalır, sıralı, geçersiz satır atılır
assert(shipping_normalize(['rates' => [
    ['desi' => '2', 'price' => '55'],
    ['desi' => '1', 'price' => '40'],
    ['desi' => '1', 'price' => '49'],
    ['desi' => '', 'price' => '9'],
]])['rates'] === [1 => 49, 2 => 55]);
assert(shipping_normalize(['rates' => []])['rates'] === []);
assert(shipping_normalize(['default_desi' => ''])['default_desi'] === 1.0);
assert(shipping_normalize(['free_limit' => '-5'])['free_limit'] === 0);

// Desi toplamı: 0,4×2 + boş(→1)×1 = 1,8 → 2; dijital sayılmaz
$lines = [
    ['is_digital' => 0, 'qty' => 2, 'desi' => '0.4'],
    ['is_digital' => 0, 'qty' => 1, 'desi' => null],
    ['is_digital' => 1, 'qty' => 3, 'desi' => '5'],
];
assert(shipping_desi_total($lines, 1.0) === 2);
// Kayan nokta: 1,1 + 1,9 = 3 (4 değil)
assert(shipping_desi_total([['is_digital' => 0, 'qty' => 1, 'desi' => '1.1'], ['is_digital' => 0, 'qty' => 1, 'desi' => '1.9']], 1.0) === 3);

// Yalnızca dijital
assert(shipping_desi_total([['is_digital' => 1, 'qty' => 1, 'desi' => '2']], 1.0) === 0);
assert(shipping_fee_for(0, 100, $cfg) === 0);

// Tam eşleşme, boşluk (≥ olan en küçük satır), tablo aşımı
assert(shipping_fee_for(1, 100, $cfg) === 49);
assert(shipping_fee_for(2, 100, $cfg) === 62);
assert(shipping_fee_for(5, 100, $cfg) === 62 + 2 * 8);

// Ücretsiz kargo limiti; 0 = kapalı
assert(shipping_fee_for(5, 500, $cfg) === 0);
assert(shipping_fee_for(1, 900, array_merge($cfg, ['free_limit' => 0])) === 49);

// Kalan tutar notu
assert(shipping_free_remaining_with($lines, 420, $cfg) === 80);
assert(shipping_free_remaining_with([['is_digital' => 1, 'qty' => 1, 'desi' => null]], 100, $cfg) === 0);
assert(shipping_free_remaining_with($lines, 100, array_merge($cfg, ['free_limit' => 0])) === 0);

// Final review: kitap sayfasındaki kargo metni ayarlardan gelmeli (eskiden "49 TL / 500 TL" sabitti)
assert(shipping_summary(SHIPPING_DEFAULTS) === 'Kargo 49 ₺. 500 ₺ ve üzeri siparişlerde kargo ücretsizdir.');
assert(shipping_summary($cfg) === 'Kargo 49 ₺’den başlar, sepetteki kitapların desisine göre hesaplanır. 500 ₺ ve üzeri siparişlerde kargo ücretsizdir.');
assert(shipping_summary(array_merge($cfg, ['free_limit' => 0, 'rates' => [2 => 1250]])) === 'Kargo 1.250 ₺’den başlar, sepetteki kitapların desisine göre hesaplanır.');

// Final review: geçersiz desi sessizce varsayılana düşmemeli
assert(shipping_desi_input('') === ['ok' => true, 'value' => null]);
assert(shipping_desi_input('1,5') === ['ok' => true, 'value' => 1.5]);
assert(shipping_desi_input(' 0.333 ') === ['ok' => true, 'value' => 0.33]);
assert(shipping_desi_input('1,5 kg')['ok'] === false);
assert(shipping_desi_input('1.234,5')['ok'] === false);
assert(shipping_desi_input('abc')['ok'] === false);
assert(shipping_desi_input('0')['ok'] === false);
assert(shipping_desi_input('99999')['ok'] === false);
assert(shipping_desi_input('999,99')['ok'] === true);

echo "OK\n";
