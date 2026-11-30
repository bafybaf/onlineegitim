<?php
declare(strict_types=1);

function ensure_home_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (oi_schema_fresh()) {
        return;
    }
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS home_slides (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              badge VARCHAR(80) NOT NULL DEFAULT '',
              title VARCHAR(200) NOT NULL,
              title_accent VARCHAR(200) NOT NULL DEFAULT '',
              accent_class VARCHAR(16) NOT NULL DEFAULT 'accent',
              body TEXT NOT NULL,
              btn1_label VARCHAR(80) NOT NULL DEFAULT '',
              btn1_url VARCHAR(255) NOT NULL DEFAULT '',
              btn2_label VARCHAR(80) NOT NULL DEFAULT '',
              btn2_url VARCHAR(255) NOT NULL DEFAULT '',
              btn2_kind VARCHAR(16) NOT NULL DEFAULT 'link',
              image VARCHAR(255) NOT NULL DEFAULT '',
              alt VARCHAR(160) NOT NULL DEFAULT '',
              active TINYINT(1) NOT NULL DEFAULT 1,
              sort SMALLINT NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        db()->exec(
            "CREATE TABLE IF NOT EXISTS home_highlights (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              mark VARCHAR(16) NOT NULL DEFAULT '',
              label VARCHAR(160) NOT NULL,
              active TINYINT(1) NOT NULL DEFAULT 1,
              sort SMALLINT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable) {
        return;
    }
    home_seed_if_empty();
}

function home_seed_if_empty(): void
{
    try {
        $n = (int) db()->query('SELECT COUNT(*) FROM home_slides')->fetchColumn();
    } catch (Throwable) {
        return;
    }
    if ($n < 1) {
        home_insert_banner_slides();
    }
    home_sync_banner_slide();
    home_ensure_dkab_2027_slide();
    try {
        $h = (int) db()->query('SELECT COUNT(*) FROM home_highlights')->fetchColumn();
    } catch (Throwable) {
        return;
    }
    if ($h < 1) {
        $insH = db()->prepare('INSERT INTO home_highlights (mark, label, active, sort) VALUES (?,?,1,?)');
        $insH->execute(['🎓', 'Uzman Akademisyenlerden Dersler', 10]);
        $insH->execute(['🎥', 'Canlı Dersler + Video Dersler', 20]);
        $insH->execute(['📝', 'Deneme Sınavları', 30]);
        $insH->execute(['📚', 'Alan Kitapları', 40]);
    }
}

function home_insert_banner_slides(): void
{
    $ins = db()->prepare(
        'INSERT INTO home_slides (badge, title, title_accent, accent_class, body, btn1_label, btn1_url, btn2_label, btn2_url, btn2_kind, image, alt, active, sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1,?)'
    );
    $ins->execute([
        '', 'DHBT 2026', '', 'accent', '', '', 'program/dhbt-2026', '', '', 'link',
        'assets/img/slider.png', '2026 DHBT ücretsiz soru çözüm kampı', 10,
    ]);
    $ins->execute([
        '', 'Canlı ders', '', 'accent', '', '', 'uyelik-ders', '', '', 'link',
        'assets/img/slider2.png', 'Ücretsiz online canlı ve video kayıt dersler', 20,
    ]);
}

function home_sync_banner_slide(): void
{
    try {
        if (setting('home_banner_rev') === 'slider-png-v2') {
            return;
        }
        db()->exec('DELETE FROM home_slides');
        home_insert_banner_slides();
        setting_set('home_banner_rev', 'slider-png-v2');
    } catch (Throwable) {
    }
}

function home_ensure_dkab_2027_slide(): void
{
    try {
        $img = 'assets/img/slider-dkab-2027.jpg';
        $st = db()->prepare('SELECT id FROM home_slides WHERE image = ? OR btn1_url IN (?, ?) LIMIT 1');
        $st->execute([$img, 'dkab-2027', 'dkab-2027.php']);
        if ($st->fetch()) {
            return;
        }
        $ins = db()->prepare(
            'INSERT INTO home_slides (badge, title, title_accent, accent_class, body, btn1_label, btn1_url, btn2_label, btn2_url, btn2_kind, image, alt, active, sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1,?)'
        );
        $ins->execute([
            '', '2027 DKAB', '', 'accent', '', '', 'dkab-2027', '', '', 'link',
            $img, '2027 DKAB-ÖABT ücretsiz hazırlık dersleri', 5,
        ]);
    } catch (Throwable) {
    }
}

function home_slides(bool $activeOnly = true): array
{
    try {
        $sql = 'SELECT * FROM home_slides';
        if ($activeOnly) {
            $sql .= ' WHERE active = 1';
        }
        $sql .= ' ORDER BY sort, id';
        return db()->query($sql)->fetchAll();
    } catch (Throwable) {
        return [];
    }
}

function home_highlights(bool $activeOnly = true): array
{
    try {
        $sql = 'SELECT * FROM home_highlights';
        if ($activeOnly) {
            $sql .= ' WHERE active = 1';
        }
        $sql .= ' ORDER BY sort, id';
        return db()->query($sql)->fetchAll();
    } catch (Throwable) {
        return [];
    }
}

function home_slide(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM home_slides WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function home_highlight(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM home_highlights WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function home_public_href(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '#') {
        return '';
    }
    if (preg_match('#^(https?:|mailto:|tel:)#i', $raw)) {
        return $raw;
    }
    return page_url(ltrim($raw, '/'));
}

function home_image_src(string $path): string
{
    $src = function_exists('catalog_media_src') ? catalog_media_src($path) : '';
    if ($src !== '') {
        return $src;
    }
    $path = trim($path);
    return $path !== '' ? url($path) : '';
}

function home_accent_class(string $kind): string
{
    return $kind === 'navy' ? 'text-navy' : 'text-accent';
}

function home_next_sort(string $table): int
{
    $safe = $table === 'home_highlights' ? 'home_highlights' : 'home_slides';
    try {
        return (int) db()->query('SELECT COALESCE(MAX(sort), 0) FROM `' . $safe . '`')->fetchColumn() + 10;
    } catch (Throwable) {
        return 10;
    }
}
