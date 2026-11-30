# Desiye göre kargo ücreti — kısa tasarım

Tarih: 2026-11-30 · Boyut: küçük değişiklik

## Amaç
Kargo ücreti bugün koda gömülü: basılı kitap varsa 49 ₺, sepet 500 ₺ ve üzeriyse ücretsiz
(`sepet.php:40` ve `api/cart.php:131`'de iki ayrı kopya). Yönetici bu değerleri panelden
göremiyor, değiştiremiyor. İstenen: kargo ücreti desiye göre hesaplansın, sepet büyüdükçe
artsın, fiyatlar ve ücretsiz kargo limiti panelden belirlensin.

## Hedefler
- Kargo yalnızca basılı (fiziki) kitaplarda. Dijital kitap ve programlarda kargo yok.
- Her kitabın bir desisi olur. Sepetin toplam desisi = Σ (kitap desisi × adet), yalnızca basılı kitaplar.
- Panelde desi → fiyat tablosu. Toplam desiye göre ücret bu tablodan bulunur.
- Ücretsiz kargo limiti panelden ayarlanır (bugünkü 500 ₺ kuralı korunur).
- Sepette gösterilen ve ödemede alınan kargo ücreti her zaman aynıdır.

## Hedef olmayanlar
- Şehre/bölgeye göre fiyat, birden fazla kargo firması, kargo firması API entegrasyonu.
- Siparişte kargo tutarını ayrı sütunda saklamak (ödeme sepetinde zaten "Kargo" satırı var).

## Yaklaşımlar
- **A. Tek sabit ücret + ücretsiz limit, panelden.** En basit; sepet büyüdükçe ücret artmaz. Kullanıcının isteğini karşılamıyor.
- **B. Kitap başına desi + panelde desi fiyat tablosu (seçilen).** Kargo firmalarının hesabına uyar, büyük sepette ücret artar.
- **C. Kitap başına sabit kargo ücreti.** Desi tablosu gerektirmez ama her kitaba fiyat girilir ve kargo firmasının tarifesiyle eşleşmez.

Kullanıcı B'yi seçti; ücretsiz kargo limiti panelden değiştirilebilir olacak.

## Kararlar (kullanıcının)
- Desiye göre fiyat; her desi için fiyat panelden girilir.
- Yalnızca fiziki alışverişte kargo.
- "X ₺ üzeri kargo ücretsiz" kalır, limit panelden değişir.

## Kararlar (önerildi, kullanıcı onayladı)
- `books.desi` alanı, ondalıklı (ör. 0,5 / 1,2), kitap düzenleme formunda.
- Toplam desi bir üst tam sayıya yuvarlanır (2,3 → 3).
- Tablonun en büyük desisi aşılırsa: son satırın fiyatı + her ek desi için panelde girilen "ek desi ücreti".
- Desisi girilmemiş (boş/0) basılı kitaplar için panelden ayarlanan varsayılan desi (başlangıç 1).
- "Ücretsiz kargo" kampanyaları bugünkü gibi kargoyu sıfırlar.
- Ayarlar Admin → E-ticaret sayfasında "Kargo ayarları" kartında.

## Varsayılanlar (yayına alınınca davranış değişmesin diye)
- Fiyat tablosu: 1 desi → 49 ₺ (tek satır), ek desi ücreti 0 ₺ → her sepet bugünkü gibi 49 ₺.
- Ücretsiz kargo limiti 500 ₺. 0 = ücretsiz kargo kuralı kapalı.
- Varsayılan desi 1.

## Yapıcıya kalanlar
- Ayarların saklanma biçimi (settings tablosunda JSON olabilir).
- Tek hesaplama fonksiyonunun adı ve yeri (lib/shop.php uygun); `sepet.php` ve `api/cart.php` bunu çağırır.
- Ücretsiz kargo limiti indirim öncesi ara toplama göre mi bakılır: bugünkü davranış korunur (indirim öncesi `$sub`).
- Tablo satırlarının sıralanması, geçersiz/boş satırların atılması, aynı desinin iki kez girilmesi.
- Sepette "X ₺ daha ekleyin, kargo ücretsiz" notu (önerildi; kullanıcı itiraz etmedi).
