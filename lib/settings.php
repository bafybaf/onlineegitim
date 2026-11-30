<?php
function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($reload) {
        $cache = null;
    }
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    try {
        foreach (db()->query('SELECT k, v FROM settings') as $row) {
            $cache[$row['k']] = $row['v'];
        }
    } catch (Throwable) {
        $cache = [];
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    $v = array_key_exists($key, $all) ? (string) $all[$key] : $default;
    $secret = str_contains($key, 'pass') || str_contains($key, 'secret') || str_contains($key, 'token');
    if ($v !== '' && !$secret && function_exists('utf8_from_mojibake')) {
        $v = utf8_from_mojibake($v);
    }
    return $v;
}

function setting_set(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$key, $value]);
    settings_all(true);
}

/**
 * Kod sürümü: lib/*.php dosyalarının adı+boyutu+değişme zamanı. Deploy'da kendiliğinden değişir,
 * elle numara artırmak gerekmez.
 */
function oi_schema_rev(): string
{
    static $rev = null;
    if ($rev !== null) {
        return $rev;
    }
    $parts = [];
    foreach (glob(__DIR__ . '/*.php') ?: [] as $f) {
        $parts[] = basename($f) . ':' . (int) @filesize($f) . ':' . (int) @filemtime($f);
    }
    sort($parts);
    $rev = md5(implode('|', $parts));
    return $rev;
}

/**
 * true: bu kod sürümü için tüm ensure_*_schema() bir kez çalıştı, tabloları yeniden yoklamaya gerek yok.
 * Her istekte SHOW COLUMNS / ALTER yapmamak için (özellikle canlı derste saniyede onlarca istek gelir).
 */
function oi_schema_fresh(): bool
{
    static $fresh = null;
    if ($fresh === null) {
        $fresh = setting('oi_schema_rev') === oi_schema_rev();
    }
    return $fresh;
}

/** Sürüm eskiyse tüm şema fonksiyonlarını çalıştırır ve sürümü işaretler. Bootstrap sonunda çağrılır. */
function oi_schema_upgrade(): void
{
    if (oi_schema_fresh()) {
        return;
    }
    $names = ['ensure_shop_account_model'];
    foreach (get_defined_functions()['user'] as $fn) {
        if (preg_match('/^ensure_[a-z0-9_]*schema$/', $fn)) {
            $names[] = $fn;
        }
    }
    foreach ($names as $fn) {
        if (!function_exists($fn)) {
            continue;
        }
        try {
            $fn();
        } catch (Throwable) {
            return; // Sürümü işaretleme: bir sonraki istek yeniden dener.
        }
    }
    try {
        setting_set('oi_schema_rev', oi_schema_rev());
    } catch (Throwable) {
    }
}

function setting_bool(string $key, bool $default = false): bool
{
    $v = setting($key, $default ? '1' : '0');
    return $v === '1' || $v === 'true' || $v === 'on';
}

function app_public_url(string $path = ''): string
{
    $base = rtrim(setting('site_url'), '/');
    if ($base === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $base = ($https ? 'https' : 'http') . '://' . $host . rtrim(BASE_URL, '/');
    }
    $path = ltrim($path, '/');
    if (function_exists('pretty_path')) {
        $path = pretty_path($path);
    }
    return $path === '' ? $base : $base . '/' . $path;
}
