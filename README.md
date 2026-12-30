# İlkbyte WHMCS Modülü (beta)

Hosting firmaları için: İlkbyte sunucularını WHMCS üzerinden satın, müşteriniz client area'dan kendi sunucusunu yönetsin. [İlkbyte API 2.0](https://apidocs.ilkbyte.com/docs/2.0/overview) kullanır.

> **Beta:** Modül sahte bir WHMCS ve API dökümanına göre yazılmış sahte bir API ile test edildi. **Gerçek WHMCS ve İlkbyte hesabında henüz denenmedi.** Canlıya almadan önce aşağıdaki deneme listesini uygulayın.

## Ne yapar

- Ödeme gelince sunucu açar, gecikince kapatır, ödenince açar, iptalde **siler**.
- Her müşteriye ayrı özel ağ açar.
- **Müşteri:** durum, IP, trafik, başlat / kapat / yeniden başlat, rDNS, kurtarma modu, snapshot (ürün ayarına bağlı).
- **Yönetici:** hesap özeti ve bakiye, sunucu listesi, DNS yönetimi.

Desteklenmeyenler: web konsolu, yeniden kurulum, paket yükseltme (API'de yok); hazır imajdan kurulum, ek hizmet satın alma, zamanlanmış snapshot, IP logları. Arayüz Türkçedir.

## Kurulum

Gereksinim: WHMCS 8.x, PHP 7.4+ (8.3 ile test edildi), cURL.

1. `modules/` klasörünü WHMCS kök dizinine kopyalayın.
2. İlkbyte panelinde API anahtarı oluşturun.
3. **System Settings > Servers > Add New Server:** Module `İlkbyte`, Hostname `api.ilkbyte.com`, Username = Access Key, Password = Secret Key. **Test Connection** çalıştırın.
4. Sunucuyu bir sunucu grubuna ekleyin.
5. Ürün oluşturun, **Module Settings** sekmesinde İlkbyte'ı ve grubu seçin, paketi ve imajı belirleyin.
6. İsteğe bağlı: müşteri işletim sistemi seçsin isterseniz `Image` adlı yapılandırılabilir seçenek ekleyin; değerler `os:1|Ubuntu 22.04`, `app:2|Minio` biçiminde olmalı.
7. İsteğe bağlı: **Addon Modules** altından "İlkbyte" eklentisini etkinleştirin.

Mevcut bir sunucuyu müşteriye bağlamak için hizmet sayfasındaki **İlkbyte sunucu adı** alanına adını yazıp kaydedin (bağlanamazsa nedeni Activity Log'da görünür). Elle bağlanan sunucu müşteriye özel ağa taşınmaz.

Eski 1.0 eklentisinden geçiyorsanız `modules/addons/ilkbyte_addon` klasörünü **önce tamamen silin**; eski `hooks.php` kalmamalı.

## Bilmeniz gerekenler

- İptal ve otomatik sonlandırma (Automation Settings > Terminate) sunucuyu **geri alınamaz** şekilde siler.
- Sunucu ücretleri sizin İlkbyte bakiyenizden düşer.
- Askıya alma API'de olmadığı için sunucu kapatılır; İlkbyte faturalaması sürer.
- Aynı İlkbyte hesabını iki ayrı WHMCS'te kullanmayın (müşteri ağ adları çakışır).
- API anahtarları İlkbyte'ın istediği gibi sorgu dizesinde gönderilir; modül bu adresi loglamaz.

## Canlı deneme listesi

Ucuz bir paketle, sırayla: bağlantı testi → paket/imaj listesinin dolması → sipariş ve kurulum → sunucuya parolayla giriş → client area'da her düğme → iki ayrı müşteri sunucusunun birbirine özel IP'den **erişememesi** → askıya alma ve geri açma → trafik için cron → sonlandırma ve İlkbyte panelinde silindiğinin kontrolü. Sorunlarda **Utilities > Logs > Module Log**'u açın.

## Test

    php tests/run.php

Lisans: Apache 2.0
