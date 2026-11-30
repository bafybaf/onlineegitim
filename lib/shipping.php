<?php
/**
 * Desiye göre kargo ücreti. Ayarlar settings.shipping_config (JSON) içinde; panel: Admin → E-ticaret.
 * Kargo yalnızca basılı kitaplarda alınır. Saf fonksiyonlar DB'siz test edilir: tests/shipping_test.php
 */

const SHIPPING_DEFAULTS = [
    'rates' => [1 => 49],
    'extra_per_desi' => 0,
    'default_desi' => 1.0,
    'free_limit' => 500,
];

/** "1,5" ve "1.5" → 1.5; geçersizse 0.0 */
function shipping_parse_decimal(string|int|float|null $v): float
{
    if ($v === null) {
        return 0.0;
    }
    if (is_int($v) || is_float($v)) {
        return (float) $v;
    }
    $s = str_replace(',', '.', trim($v));
    return is_numeric($s) ? (float) $s : 0.0;
}

function shipping_normalize(array $in): array
{
    $rates = [];
    foreach ((array) ($in['rates'] ?? []) as $k => $row) {
        // Hem form biçimi [['desi'=>..,'price'=>..]] hem kayıtlı biçim [desi => price] kabul edilir.
        if (is_array($row)) {
            $desiRaw = $row['desi'] ?? '';
            $priceRaw = $row['price'] ?? '';
        } else {
            $desiRaw = (string) $k;
            $priceRaw = $row;
        }
        if (trim((string) $desiRaw) === '' || trim((string) $priceRaw) === '') {
            continue;
        }
        $desi = (int) round(shipping_parse_decimal($desiRaw));
        $price = (int) round(shipping_parse_decimal($priceRaw));
        if ($desi < 1 || $price < 0) {
            continue;
        }
        $rates[$desi] = $price;
    }
    ksort($rates);
    $default = shipping_parse_decimal($in['default_desi'] ?? null);
    return [
        'rates' => $rates,
        'extra_per_desi' => max(0, (int) round(shipping_parse_decimal($in['extra_per_desi'] ?? null))),
        'default_desi' => $default > 0 ? $default : 1.0,
        'free_limit' => max(0, (int) round(shipping_parse_decimal($in['free_limit'] ?? null))),
    ];
}

function shipping_config(): array
{
    $raw = function_exists('setting') ? setting('shipping_config') : '';
    $data = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return SHIPPING_DEFAULTS;
    }
    $cfg = shipping_normalize($data);
    return $cfg['rates'] === [] ? SHIPPING_DEFAULTS : $cfg;
}

/** Kaydeder; hata varsa mesaj döner ve kaydetmez. */
function shipping_config_save(array $in): ?string
{
    $cfg = shipping_normalize($in);
    if ($cfg['rates'] === []) {
        return 'En az bir desi satırı girin.';
    }
    setting_set('shipping_config', (string) json_encode($cfg));
    return null;
}

/** Basılı kitapların toplam desisi, yukarı yuvarlanmış. Basılı kitap yoksa 0. */
function shipping_desi_total(array $lines, float $defaultDesi): int
{
    $sum = 0.0;
    foreach ($lines as $line) {
        if (!empty($line['is_digital'])) {
            continue;
        }
        $desi = shipping_parse_decimal($line['desi'] ?? null);
        if ($desi <= 0) {
            $desi = $defaultDesi;
        }
        $sum += $desi * max(1, (int) ($line['qty'] ?? 1));
    }
    return $sum > 0 ? (int) ceil(round($sum, 2)) : 0;
}

function shipping_fee_for(int $desi, int $subtotal, array $cfg): int
{
    if ($desi <= 0) {
        return 0;
    }
    $limit = (int) ($cfg['free_limit'] ?? 0);
    if ($limit > 0 && $subtotal >= $limit) {
        return 0;
    }
    $rates = (array) ($cfg['rates'] ?? []);
    if ($rates === []) {
        $rates = SHIPPING_DEFAULTS['rates'];
    }
    ksort($rates);
    foreach ($rates as $d => $price) {
        if ($desi <= (int) $d) {
            return (int) $price;
        }
    }
    $maxDesi = (int) array_key_last($rates);
    return (int) $rates[$maxDesi] + ($desi - $maxDesi) * (int) ($cfg['extra_per_desi'] ?? 0);
}

function shipping_fee_for_lines(array $lines, int $subtotal): int
{
    $cfg = shipping_config();
    return shipping_fee_for(shipping_desi_total($lines, (float) $cfg['default_desi']), $subtotal, $cfg);
}

/** Ücretsiz kargoya kalan tutar; basılı kitap yoksa ya da limit kapalıysa 0. */
function shipping_free_remaining_with(array $lines, int $subtotal, array $cfg): int
{
    $limit = (int) ($cfg['free_limit'] ?? 0);
    if ($limit <= 0 || shipping_desi_total($lines, (float) ($cfg['default_desi'] ?? 1.0)) === 0) {
        return 0;
    }
    return max(0, $limit - $subtotal);
}

function shipping_free_remaining(array $lines, int $subtotal): int
{
    return shipping_free_remaining_with($lines, $subtotal, shipping_config());
}
