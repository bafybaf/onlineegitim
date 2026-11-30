# Desiye Göre Kargo Ücreti Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Kitap siparişlerinde kargo ücretini basılı kitapların toplam desisine göre, panelden girilen fiyat tablosu ve ücretsiz kargo limitiyle hesaplamak.

**Architecture:** Hesaplama DB'siz saf fonksiyonlar olarak yeni `lib/shipping.php`'de durur; ayarlar `settings` tablosunda tek JSON anahtarında (`shipping_config`). `sepet.php` ve `api/cart.php` bugünkü sabit `49 / 500` satırlarını tek fonksiyon çağrısıyla değiştirir. `books.desi` sütunu mevcut `ensure_shop_catalog_schema()` kalıbıyla eklenir.

**Tech Stack:** PHP 8.1+ (düz PHP, framework yok), MariaDB, PDO. Test çatısı yok: testler `php tests/<ad>_test.php` ile çalışan, `assert` kullanan düz betikler.

**Spec:** `docs/superpowers/specs/2026-11-30-kargo-desi-design.md`

## Global Constraints

- Kargo yalnızca basılı kitaplarda (`is_digital` boş/0). Dijital kitap ve programlar desi toplamına girmez.
- Toplam desi = Σ (kitap desisi × adet), sonra `ceil` (2,3 → 3).
- Desisi boş/0 olan basılı kitap varsayılan desiyi kullanır.
- Tablonun en büyük desisi aşılırsa: o satırın fiyatı + (toplam desi − en büyük desi) × ek desi ücreti.
- Ücretsiz kargo: `free_limit > 0` ve indirim öncesi ara toplam ≥ `free_limit` ise kargo 0. `free_limit = 0` kuralı kapatır.
- "Ücretsiz kargo" kampanyası (`campaign_resolve_for_cart`) kargoyu bugünkü gibi sıfırlamaya devam eder.
- Varsayılanlar (ayar hiç kaydedilmemişse): `rates = [1 => 49]`, `extra_per_desi = 0`, `default_desi = 1`, `free_limit = 500`. Bu, bugünkü davranışla birebir aynıdır.
- Tutarlar tam sayı ₺ (projede fiyatlar `INT`).
- Arayüz metinleri Türkçe.

## Review Focus

- Yönetici ondalığı virgülle girer ("1,5"): 1.5 olarak okunmalı, 1 ya da 15 değil. → Task 1 testi `parse_decimal`.
- Tablo boşluklu girilir (1 ve 3 desi var, sepet 2 desi): 3 desinin fiyatı uygulanmalı (≥ olan en küçük satır), 0 değil. → Task 1 testi `gap`.
- Yönetici tablonun tüm satırlarını silip kaydeder: kargo sessizce 0'a düşmemeli; kayıt reddedilir, okuma varsayılana döner. → Task 1 testleri `empty_rates`.
- Sepette yalnızca dijital kitap/program: kargo 0 ve "ücretsiz kargoya X ₺ kaldı" notu görünmemeli. → Task 1 testi `digital_only`, Task 3 kontrolü.
- Sepet tutarı ve ödemede alınan tutar farklı çıkmamalı (ikisi de aynı fonksiyondan). → Task 3 doğrulaması.

---

### Task 0: Sipay etiket düzeltmesini ayrı commit et

Çalışma kopyasında zaten hazır olan `admin/odeme.php` değişikliği (Sipay alan etiketleri + karşılaştırma kartı). `admin/canli.php`'ye dokunma.

- [ ] **Step 1:** `php -l admin/odeme.php` → `No syntax errors`
- [ ] **Step 2: Commit**

```bash
git add admin/odeme.php
git commit -m "Admin: Sipay field labels match the Sipay panel, show values to compare"
```

### Task 1: Kargo hesaplama ve ayarlar (`lib/shipping.php`)

**Files:**
- Create: `lib/shipping.php`
- Create: `tests/shipping_test.php`
- Modify: `lib/bootstrap.php` (shop_catalog.php require'ından sonra `require_once __DIR__ . '/shipping.php';`)

**Interfaces:**
- Produces:
  - `shipping_parse_decimal(string|int|float|null $v): float` — virgül/nokta kabul eder, geçersizse 0.0.
  - `shipping_normalize(array $in): array` — `['rates' => array<int,int>, 'extra_per_desi' => int, 'default_desi' => float, 'free_limit' => int]`. `rates` girişi `[['desi' => '1', 'price' => '49'], …]` listesi; desi < 1 ya da fiyat < 0 satırları atılır, aynı desi tekrarında sonuncu kalır, anahtara göre artan sıralı. Negatifler 0'a çekilir; `default_desi` boş/0 ise 1.
  - `shipping_config(): array` — `setting('shipping_config')` JSON'ını `shipping_normalize`'dan geçirir; ayar yoksa ya da `rates` boşsa yukarıdaki varsayılanlar.
  - `shipping_config_save(array $in): ?string` — normalize eder; `rates` boşsa kaydetmez ve hata metni döner (`'En az bir desi satırı girin.'`), yoksa `setting_set('shipping_config', json_encode(...))` ve `null`.
  - `shipping_desi_total(array $lines, float $defaultDesi): int` — `$lines` öğeleri `is_digital`, `qty`, `desi` alanlı (sepet ve `api/cart.php` satırları zaten bu biçimde, `desi` Task 2'den gelir).
  - `shipping_fee_for(int $desi, int $subtotal, array $cfg): int`
  - `shipping_fee_for_lines(array $lines, int $subtotal): int` — yukarıdakileri `shipping_config()` ile birleştirir; Task 3 bunu çağırır.
  - `shipping_free_remaining(array $lines, int $subtotal): int` — basılı kitap yoksa ya da `free_limit = 0` ise 0; yoksa `max(0, free_limit − subtotal)`.

- [ ] **Step 1: Failing test yaz** — `tests/shipping_test.php`: `require __DIR__ . '/../lib/shipping.php';` (DB'siz; `shipping_config*` test edilmez, yalnızca saf fonksiyonlar). Her durum `assert(... === ...)` ve sonunda `echo "OK\n";`.

```php
$cfg = shipping_normalize(['rates' => [['desi'=>'1','price'=>'49'],['desi'=>'3','price'=>'62']], 'extra_per_desi'=>'8', 'default_desi'=>'1', 'free_limit'=>'500']);
// parse_decimal
assert(shipping_parse_decimal('1,5') === 1.5);
assert(shipping_parse_decimal('2.25') === 2.25);
assert(shipping_parse_decimal('abc') === 0.0);
// normalize: tekrar eden desi sonuncusu, sıralı, geçersiz satır atılır
assert(shipping_normalize(['rates'=>[['desi'=>'2','price'=>'55'],['desi'=>'1','price'=>'40'],['desi'=>'1','price'=>'49'],['desi'=>'','price'=>'9']]])['rates'] === [1=>49, 2=>55]);
// empty_rates
assert(shipping_normalize(['rates'=>[]])['rates'] === []);
// desi toplamı: 0,4×2 + boş desi(→1)×1 = 1,8 → 2; dijital sayılmaz
$lines = [['is_digital'=>0,'qty'=>2,'desi'=>'0.4'], ['is_digital'=>0,'qty'=>1,'desi'=>null], ['is_digital'=>1,'qty'=>3,'desi'=>'5']];
assert(shipping_desi_total($lines, 1.0) === 2);
// digital_only
assert(shipping_desi_total([['is_digital'=>1,'qty'=>1,'desi'=>'2']], 1.0) === 0);
assert(shipping_fee_for(0, 100, $cfg) === 0);
// tam eşleşme, gap, aşım
assert(shipping_fee_for(1, 100, $cfg) === 49);
assert(shipping_fee_for(2, 100, $cfg) === 62);          // gap: ≥ olan en küçük satır
assert(shipping_fee_for(5, 100, $cfg) === 62 + 2 * 8);  // aşım
// ücretsiz limit; 0 = kapalı
assert(shipping_fee_for(5, 500, $cfg) === 0);
assert(shipping_fee_for(1, 900, array_merge($cfg, ['free_limit'=>0])) === 49);
```

- [ ] **Step 2:** `C:/xampp/php/php.exe tests/shipping_test.php` → FAIL (`lib/shipping.php` yok).
- [ ] **Step 3:** `lib/shipping.php`'yi yukarıdaki imzalarla yaz. `shipping_desi_total`'da toplamı `ceil(round($sum, 2))` ile yuvarla: kayan nokta hatası (1,1 + 1,9 = 3,0000000001) 3 desiyi 4'e çıkarmasın — testlere `assert(shipping_desi_total([['is_digital'=>0,'qty'=>1,'desi'=>'1.1'],['is_digital'=>0,'qty'=>1,'desi'=>'1.9']], 1.0) === 3);` ekle. `shipping_config*` `setting()`/`setting_set()` kullanır (bootstrap'ta yüklü); test dosyası bunları çağırmaz.
- [ ] **Step 4:** Test → `OK`. `php -l lib/shipping.php lib/bootstrap.php` temiz.
- [ ] **Step 5: Commit** — `git add lib/shipping.php tests/shipping_test.php lib/bootstrap.php` · `"Shipping: desi-based fee calculation and settings"`

### Task 2: `books.desi` sütunu ve kitap formu

**Files:**
- Modify: `lib/shop_catalog.php:105-122` (sütun listesine `'desi' => 'DECIMAL(5,2) NULL'`)
- Modify: `sql/schema.sql`, `sql/install.sql` (books tablosuna `desi DECIMAL(5,2) DEFAULT NULL`, `pages`'ten sonra)
- Modify: `includes/manage_book.php` (varsayılan dizi, `post('desi')` okuma, INSERT/UPDATE, form alanı `pages` alanının yanında)

**Interfaces:**
- Consumes: `shipping_parse_decimal()` (Task 1)
- Produces: `books.desi` (NULL = varsayılan desi). `SELECT * FROM books` kullanan sepet/ödeme satırları `desi` alanını kendiliğinden taşır.

- [ ] **Step 1:** Form alanı: etiket `Desi`, `type="text" inputmode="decimal"`, ipucu `Boş bırakılırsa varsayılan desi kullanılır. Dijital kitapta kullanılmaz.`; kaydederken `shipping_parse_decimal(post('desi'))`, `> 0` ise değer, değilse `NULL`.
- [ ] **Step 2:** Doğrula (yerel MySQL açıkken): bootstrap bir kez çalışınca `SHOW COLUMNS FROM books LIKE 'desi'` bir satır döner; panelden bir kitaba `1,5` girip kaydedince `SELECT desi FROM books WHERE id=?` → `1.50`; boşaltınca `NULL`.
- [ ] **Step 3: Commit** — `"Books: desi field for shipping"`

### Task 3: Sepet ve ödemede kullan

**Files:**
- Modify: `sepet.php:40` (ve `:175` civarı özet)
- Modify: `api/cart.php:131`

**Interfaces:**
- Consumes: `shipping_fee_for_lines(array $lines, int $subtotal): int`, `shipping_free_remaining(array $lines, int $subtotal): int` (Task 1)

- [ ] **Step 1:** `sepet.php:40` → `$ship = shipping_fee_for_lines($rows, $sub);` (`$rows` yalnız kitaplar; programlar dijital). Sonraki kampanya satırları aynen kalır.
- [ ] **Step 2:** `api/cart.php:131` → `$ship = shipping_fee_for_lines($lines, $sub);` — indirimden önce, bugünkü yerinde (`$sub` o noktada indirim öncesi). `$mode === 'dijital'` → 0 satırı kalır.
- [ ] **Step 3:** Sepet özetinde Kargo satırının altına, `$ship > 0` ve `shipping_free_remaining($rows, $sub) > 0` ise: `<p class="text-xs text-muted">Kargonun ücretsiz olması için <?= money($kalan) ?> daha ekleyin.</p>`
- [ ] **Step 4: Doğrula** (yerel sunucu, ayar kaydedilmemişken): 1 basılı kitaplı sepet → Kargo 49 ₺ (bugünküyle aynı); ≥ 500 ₺ → Ücretsiz; yalnızca dijital → Ücretsiz ve not yok. Ödeme başlatınca oluşan `payments` sepetindeki `Kargo` satırı sepette gösterilenle aynı.
- [ ] **Step 5: Commit** — `"Cart/checkout: shipping fee from desi table"`

### Task 4: Admin → E-ticaret "Kargo ayarları" kartı

**Files:**
- Modify: `admin/eticaret.php` (POST işleyicisi mevcut `shop_books_visible` kalıbıyla, `post('action') === 'shipping_save'`; kart "Mağaza özeti" kartının altına)

**Interfaces:**
- Consumes: `shipping_config(): array`, `shipping_config_save(array $in): ?string` (Task 1)

- [ ] **Step 1:** POST: `shipping_config_save(['rates' => $_POST['rates'] ?? [], 'extra_per_desi' => post('extra_per_desi'), 'default_desi' => post('default_desi'), 'free_limit' => post('free_limit')])`; hata varsa `flash_error`, yoksa `flash_ok('Kargo ayarları kaydedildi.')`; `redirect` aynı sayfaya.
- [ ] **Step 2:** Kart: başlık `Kargo ayarları`; tablo satırları `rates[i][desi]`, `rates[i][price]` (mevcut `shipping_config()['rates']`'ten doldurulur) + her satırda Sil düğmesi + `Satır ekle` düğmesi (küçük satır içi JS, yeni satırın indisi `Date.now()`); alanlar: `Tablonun üstündeki her ek desi için (₺)`, `Varsayılan desi (desisi girilmemiş kitaplar)`, `Ücretsiz kargo limiti (₺, 0 = kapalı)`. Altta not: `Kargo yalnızca basılı kitaplarda alınır. Toplam desi yukarı yuvarlanır.`
- [ ] **Step 3: Doğrula:** tabloya 1→49, 2→55, 3→62, ek 8, limit 750 kaydet; sayfa yeniden açılınca değerler aynı; 0,5 desilik kitaptan 5 adet (2,5 → 3 desi) sepette 62 ₺; tüm satırları silip kaydet → hata mesajı, eski tablo duruyor.
- [ ] **Step 4: Commit** — `"Admin: shipping settings card (desi price table, free limit)"`
