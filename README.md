# ⚡ Hız Testi (Modern Speedtest — TR / EN · PHP 7.4 – 8.6)

[![Open in GitHub Codespaces](https://github.com/codespaces/badge.svg)](https://codespaces.new/haktanbozer/speedtest)

Kendi sunucunuzda veya **GitHub Codespaces** bulut ortamında çalıştırabileceğiniz; **Türkçe (birincil)** ve **İngilizce (ikincil)** dil destekli, **PHP 7.4 – 8.6** uyumlu, güvenli HTML5 İnternet Hız Testi uygulaması.

![Test sürerken ana sayfa](docs/images/test-calisirken.jpg)

**İçindekiler:** [Özellikler](#-özellikler-tr) · [Ekran görüntüleri](#-ekran-görüntüleri) · [Kurulum sihirbazı](#-kurulum-sihirbazı-cpanel-plesk-vps) · [Docker](#-docker) · [Yönetim paneli](#-yönetim-paneli-admin) · [nginx](#-nginx) · [English](#-english-overview)

## 🚀 Özellikler (TR)

* **Çift dilli arayüz (TR / EN)**, Koyu/Açık tema, `Mbps` / `MB/s`, çoklu/tekli akış, canlı grafik, bağlantı kalitesi analizi, IP gizleme, yerel test geçmişi.
* **Kararlılık Testi** (`stability.html`): ping, jitter ve paket kaybı izleme, CSV indirme.
* **Telemetri + paylaşılabilir sonuç kartı** (`results/`), gizlilik politikası penceresi.
* **Veritabanı destekli Yönetim Paneli** (`admin/`): aşağıya bakın.
* **PHP 7.4 – 8.6** uyumlu (gerekli eklentiler: `mbstring`, `gd`, `pdo` ve veritabanınızın PDO sürücüsü; güvenlik güncellemesi alan bir PHP 8 sürümü önerilir), SSRF/IP doğrulaması, sıkı CSP ve güvenlik başlıkları, GitHub Actions ile PHP 8.6 + Playwright uçtan uca testi.

## 📸 Ekran Görüntüleri

Görseller örnek verilerle hazırlanmıştır; IP adresleri ve servis sağlayıcı adları gerçek değildir.

| Test sonucu | Kararlılık testi |
|---|---|
| ![Tamamlanmış test](docs/images/test-sonuc.jpg) | ![Kararlılık testi](docs/images/kararlilik-testi.jpg) |

| Panel: Genel Bakış | Panel: Ayarlar |
|---|---|
| ![Yönetim paneli genel bakış](docs/images/panel-genel-bakis.jpg) | ![Yönetim paneli ayarlar sekmesi](docs/images/panel-ayarlar.jpg) |

| Telefonda, açık tema | Paylaşılan sonuç kartı |
|---|---|
| <img src="docs/images/test-mobil.jpg" alt="Telefon görünümü" width="260"> | ![Sonuç kartı](docs/images/sonuc-karti.png) |

## 📦 Kurulum

### 🧙 Kurulum Sihirbazı (cPanel, Plesk, VPS)

1. **Dosyaları yükleyin.** Dosyaları web klasörüne kopyalayın. MySQL/PostgreSQL kullanacaksanız boş veritabanını ve kullanıcısını hosting panelinizde oluşturun.
2. **Anahtarı girin.** Tarayıcıda `https://siteniz/install.php` adresini açın. Sunucudaki `results/setup_key.php` dosyasında yazan anahtarı sihirbaza yazın. Bu anahtar, siteyi sizden önce başkasının kurmasını engeller.

   <img src="docs/images/kurulum-1-anahtar.jpg" alt="Adım 1: kurulum anahtarı" width="560">
3. **Veritabanını seçin.** Bağlantı bu adımda denenir, tablolar kurulum sonunda otomatik oluşturulur.

   <img src="docs/images/kurulum-2-veritabani.jpg" alt="Adım 2: veritabanı" width="560">
4. **Yönetici hesabını oluşturun.**

   <img src="docs/images/kurulum-3-yonetici.jpg" alt="Adım 3: yönetici" width="560">
5. **Site bilgilerini girin.** Hepsini sonradan panelden değiştirebilirsiniz.

   <img src="docs/images/kurulum-4-site.jpg" alt="Adım 4: site bilgileri" width="560">
6. **Bitti.** Ayarlar `results/telemetry_settings.local.php` dosyasına yazılır ve sihirbaz kendini kilitler.

   <img src="docs/images/kurulum-5-tamam.jpg" alt="Kurulum tamamlandı" width="560">

PHP `results/` klasörüne yazamıyorsa sihirbaz, oluşturmanız gereken dosyaları içeriğiyle birlikte gösterir. Veritabanı `DB_TYPE` ortam değişkeniyle ya da `telemetry_settings.php` düzenlenerek ayarlandıysa sihirbaz açılmaz. Docker imajında sihirbaz yoktur, kurulum ortam değişkenleriyle yapılır.

### 🐳 Docker

```bash
docker build -t speedtest .
docker run -d -p 8080:80 -v speedtest-data:/database -e TELEMETRY=true -e ADMIN_USER=admin -e ADMIN_PASSWORD='uzun-bir-parola' speedtest
# Yönetim paneli: http://localhost:8080/admin/
```

`/database` (kayıtlar, yöneticiler ve ID gizleme anahtarı) `speedtest-data` diskinde kalır; `-v` olmadan konteyner silinince kaybolur.

### ☁️ GitHub Codespaces

1. **`Code` → `Codespaces` → `Create codespace`**
2. PHP 8.6 sunucusu `8080` portunda otomatik başlar. Yönetim paneli için `/install.php` adresindeki sihirbazı çalıştırın.
3. Manuel başlatma: `bash .devcontainer/start-server.sh`

## 🛠️ Kullanım ve Ayarlar

### 🔐 Yönetim Paneli (`/admin/`)

* Kullanıcılar, parola özetleri (**Argon2id / Bcrypt**), oturumlar ve giriş denemeleri **veritabanında** (`speedtest_admins`, `speedtest_admin_sessions`, `speedtest_login_attempts`) saklanır; tablolar ilk istekte otomatik oluşturulur, `speedtest_users` tablosuna dokunulmaz.
* Oturum anahtarı tarayıcıda yalnızca rastgele 256-bit `HttpOnly` çerezdir; veritabanında SHA-256 özeti tutulur. PHP `session_start()` kullanılmaz.
* **Brute-force koruması:** 15 dakikada 5 hatalı giriş yapan IP kilitlenir (HTTP 429), panelden kilit açılabilir. Aynı kullanıcı adına farklı IP'lerden gelen toplam 20 hatalı deneme de o hesabı 15 dakika kilitler; son 30 günde başarılı giriş yapılmış IP'ler bu ikinci kilitten etkilenmez. Giriş denemeleri 30 gün sonra otomatik silinir.
* **Ters proxy / Cloudflare:** Özel ağdaki proxy'ler otomatik tanınır ve `X-Forwarded-For` sağdan sola okunur. Genel IP'li proxy'leri `TRUSTED_PROXIES` ile (virgülle ayrılmış IP/CIDR), Cloudflare gibi servislerin başlığını `CLIENT_IP_HEADER=CF-Connecting-IP` ile tanımlayın. İkincisini yalnızca proxy'niz bu başlığı her istekte kendisi yazıyorsa kullanın.
* Tüm işlemler CSRF korumalıdır; panel `noindex`, `X-Frame-Options: DENY` ve sıkı CSP gönderir.
* Özellikler: genel bakış ve 14 günlük grafik, kayıt arama/filtreleme/silme, CSV dışa aktarma, hesap ve yönetici yönetimi, aktif oturumları kapatma, bakım araçları.
* **İlk yönetici:** Kurulum sihirbazında oluşturulur. Sihirbazı kullanmıyorsanız (ör. Docker) sunucudaki gizli ayardan oluşturulur:
  * `ADMIN_USER` (varsayılan `admin`) ve `ADMIN_PASSWORD` (veya `PASSWORD`) ortam değişkenleri, **ya da**
  * `results/telemetry_settings.php` içinde `$admin_initial_username` ve `$admin_initial_password_hash`.
* **Klasör adı serbesttir:** `admin/` klasörünü `yonetici/` gibi başka bir adla yayınlayabilirsiniz; tüm yollar göreceli olduğu için değişiklik gerekmez.
* **Parolayı unutursanız:** phpMyAdmin'de `TRUNCATE TABLE speedtest_admins;` çalıştırın ve ilk kurulum ayarını yeniden tanımlayıp paneli yenileyin.
* Eski `results/stats.php` ve `results/sanitycheck.php` kaldırılmıştır; `.htaccess` bu adreslere `404` döndürür.

### 🎛️ Panel Ayarları

* **Ayarlar sekmesi:** saat dilimi, site başlığı, varsayılan dil, gizlilik e-postası, logo, vurgu rengi, IP gizleme, saatlik kayıt sınırı, trafik sınırları, eski kayıtları otomatik silme ve test sunucuları.
* **Trafik sınırları:** Bir IP'nin saatlik trafiği (varsayılan 20 GB) ve sitenin günlük toplamı (varsayılan sınırsız) GB olarak ayarlanır. İndirme ve yükleme birlikte sayılır. Cloudflare veya genel IP'li bir proxy kullanıyorsanız ziyaretçi IP'sinin doğru algılanması için Yönetim Paneli bölümündeki proxy ayarlarını yapın, yoksa ziyaretçiler aynı sınırı paylaşır.
* **İSS bilgisi** `ipinfo.io` servisinden alınır ve IP başına bir gün saklanır, böylece ücretsiz sorgu hakkı boşa harcanmaz.
* **Sonuç bağlantıları** imzalıdır; numara denenerek başkasının sonucu bulunamaz. Bu özellikten önceki numaralı bağlantılar kapalıdır, isterseniz Ayarlar sekmesinden açabilirsiniz.
* **Otomatik silme** ayrı bir zamanlanmış görev gerektirmez; site kullanıldıkça günde bir kez çalışır. Bu sırada yeni test kaydedilmez veya panele girilmezse silme bir sonrakine kalır.
* **Öncelik:** ortam değişkeni → panel → `telemetry_settings.php`. Ortam değişkeniyle belirlenen ayar panelde kilitli görünür.
* **Yedekleme** (Sistem & Bakım): kayıtları, ayarları, sunucuları ve logoyu tek dosyada indirir, geri yükler. Yönetici hesapları dahil değildir. Paylaşılan bağlantılar yedekle birlikte yeni sunucuya taşınır.

### ⚙️ Diğer Ayarlar (ortam değişkenleri)

* `TITLE`, `EMAIL`, `REDACT_IP_ADDRESSES`: Site başlığı, gizlilik e-postası ve IP gizleme. Boş bırakılırsa panelden ayarlanır.
* `TIMEZONE` (varsayılan `Europe/Istanbul`): Paneldeki, CSV'deki ve sonuç kartındaki saatler. Veritabanında kayıtlar UTC tutulur.
* `TRAFFIC_LIMIT_IP_GB` (varsayılan `20`), `TRAFFIC_LIMIT_DAILY_GB` (varsayılan `0`): İndirme ve yükleme toplamı için GB cinsinden trafik sınırları; `0` sınırı kaldırır. Yalnızca backend kurulan sunucularda da geçerlidir.
* `TELEMETRY_RATE_LIMIT` (varsayılan `60`): Bir IP'nin saatte kaydedebileceği sonuç sayısı; `0` sınırı kaldırır.

### 🔗 Bağlantı Önizlemesi

Site WhatsApp veya sosyal medyada paylaşıldığında panelde belirlediğiniz başlık ve `images/preview.jpg` görseli gösterilir. Kendi görseliniz için bu dosyayı 1200×630 boyutunda bir JPEG ile değiştirin.

### 🌍 nginx

`.htaccess` yalnızca Apache'de çalışır. nginx kullanıyorsanız aynı korumayı `server` bloğuna ekleyin:

```nginx
index index.php index.html;
location ~ /(\.user\.ini|\.ht.*|[^/]*\.(sql|sqlite|db)(-wal|-shm|-journal)?|[^/]*\.(zip|rar|7z|tar|gz|tgz|bak|old|orig|log|md|ndjson)|telemetry_settings(\.local.*)?\.php|setup_key\.php|app_settings\.php|idObfuscation_salt\.php|getIP_ipInfo_apikey\.php|admin_(db|backup)\.php)$ { deny all; }
location ~ ^/(\.git|\.github|\.devcontainer|docker|docs|tests)(/|$) { deny all; }
client_max_body_size 128m;
```

Bu satırlar, PHP'yi işleyen `location ~ \.php$` bloğundan önce gelmelidir.

---

## 🌐 English Overview

A modernized, hardened self-hosted HTML5 speed test on the LibreSpeed engine, compatible with **PHP 7.4 – 8.6** (requires `mbstring`, `gd`, `pdo` and your database's PDO driver; a PHP 8 release that still gets security updates is recommended), with **Turkish (`TR`)** as primary and **English (`EN`)** as secondary UI language.

* Bilingual UI, dark/light themes, unit and stream-mode switches, live chart, quality insights, IP masking, local history, **Stability Test** (ping / jitter / packet loss + CSV).
* Telemetry with shareable result cards, privacy-policy dialog.
* **Database-backed Admin Panel** (`admin/`):
  * Admin users, **Argon2id/Bcrypt** password hashes, sessions and login attempts live in the database (tables are created automatically; `speedtest_users` is untouched).
  * Cookie holds only a random 256-bit `HttpOnly` token (SHA-256 stored server-side); no PHP sessions.
  * **Brute-force lockout:** 5 failed logins in 15 minutes lock the IP (HTTP 429); unlock from the panel. 20 failures for one username across all IPs lock that account for 15 minutes, except for IPs that signed in successfully in the last 30 days. Login attempts are deleted after 30 days.
  * **Reverse proxy / Cloudflare:** proxies on private addresses are trusted automatically and `X-Forwarded-For` is read from right to left. List public proxies in `TRUSTED_PROXIES` (comma-separated IPs/CIDRs) and name a provider header with `CLIENT_IP_HEADER=CF-Connecting-IP`, only if your proxy always sets that header itself.
  * CSRF on every action, `noindex`, `X-Frame-Options: DENY`, strict CSP.
  * Dashboard with 14-day chart, record search/filter/delete, CSV export, admin and session management, maintenance tools.
  * The setup wizard creates the first admin. Without it, the account is seeded from secret server config (no public signup): `ADMIN_USER` / `ADMIN_PASSWORD` (or `PASSWORD`) environment variables, or `$admin_initial_username` / `$admin_initial_password_hash` in `results/telemetry_settings.php`.
  * The folder can be renamed (for example `yonetici/`) because all paths are relative.
  * Lost password: run `TRUNCATE TABLE speedtest_admins;` in phpMyAdmin and set the initial credentials again.
* **Link previews:** the panel title and `images/preview.jpg` (1200×630) are shown when the site is shared. On nginx, `index.php` must come before `index.html` in the `index` directive.
* **Setup wizard:** upload the files, open `/install.php` and enter the key found in `results/setup_key.php` on the server. It creates the tables, the first admin and `results/telemetry_settings.local.php`, then locks itself. It is not part of the Docker image and stays closed when `DB_TYPE` or `telemetry_settings.php` already configures a database.
* **Panel settings:** time zone, title, language, privacy email, logo, accent color, IP masking, rate limit, automatic deletion of old records and test servers. Environment variables take precedence and lock the matching field.
* **Backup and restore** of records, settings, servers and logo (no admin accounts). Shared result links keep working after a move.
* **Traffic limits:** 20 GB per IP and hour by default, downloads and uploads together, plus an optional daily total (`TRAFFIC_LIMIT_IP_GB`, `TRAFFIC_LIMIT_DAILY_GB` or the panel).
* **Result links** are signed and cannot be guessed. Numbered links from older versions are closed unless enabled in the panel.
* Settings: `TIMEZONE` (default `Europe/Istanbul`) for displayed times, `TELEMETRY_RATE_LIMIT` (default `60` results per IP per hour, `0` = unlimited).
* Docker: mount `/database` (`-v speedtest-data:/database`) to keep results, admins and the ID salt.
* nginx ignores `.htaccess`; add the `location` rules from the nginx section above to your `server` block.
* Legacy `results/stats.php` and `results/sanitycheck.php` are removed and answer `404`.

## 📄 Lisans / License

GNU Lesser General Public License v3.0 (LGPLv3) — LibreSpeed (Federico Dossena) tabanlıdır.
