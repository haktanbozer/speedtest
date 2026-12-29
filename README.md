# ⚡ Hız Testi (Modern Speedtest — TR / EN · PHP 7.4 – 8.6)

[![Open in GitHub Codespaces](https://github.com/codespaces/badge.svg)](https://codespaces.new/haktanbozer/speedtest)

Kendi sunucunuzda veya **GitHub Codespaces** bulut ortamında çalıştırabileceğiniz; **Türkçe (birincil)** ve **İngilizce (ikincil)** dil destekli, **PHP 7.4 – 8.6** uyumlu, güvenli HTML5 İnternet Hız Testi uygulaması.

## 🚀 Özellikler (TR)

* **Çift dilli arayüz (TR / EN)**, Koyu/Açık tema, `Mbps` / `MB/s`, çoklu/tekli akış, canlı grafik, bağlantı kalitesi analizi, IP gizleme, yerel test geçmişi.
* **Kararlılık Testi** (`stability.html`): ping, jitter ve paket kaybı izleme, CSV indirme.
* **Telemetri + paylaşılabilir sonuç kartı** (`results/`), gizlilik politikası penceresi.
* **Veritabanı destekli Yönetim Paneli** (`admin/`): aşağıya bakın.
* **PHP 7.4 – 8.6** uyumlu (gerekli eklentiler: `mbstring`, `gd`, `pdo` ve veritabanınızın PDO sürücüsü; güvenlik güncellemesi alan bir PHP 8 sürümü önerilir), SSRF/IP doğrulaması, sıkı CSP ve güvenlik başlıkları, GitHub Actions ile PHP 8.6 + Playwright uçtan uca testi.

### 🔐 Yönetim Paneli (`/admin/`)

* Kullanıcılar, parola özetleri (**Argon2id / Bcrypt**), oturumlar ve giriş denemeleri **veritabanında** (`speedtest_admins`, `speedtest_admin_sessions`, `speedtest_login_attempts`) saklanır; tablolar ilk istekte otomatik oluşturulur, `speedtest_users` tablosuna dokunulmaz.
* Oturum anahtarı tarayıcıda yalnızca rastgele 256-bit `HttpOnly` çerezdir; veritabanında SHA-256 özeti tutulur. PHP `session_start()` kullanılmaz.
* **Brute-force koruması:** 15 dakikada 5 hatalı giriş yapan IP kilitlenir (HTTP 429), panelden kilit açılabilir. Aynı kullanıcı adına farklı IP'lerden gelen toplam 20 hatalı deneme de o hesabı 15 dakika kilitler; son 30 günde başarılı giriş yapılmış IP'ler bu ikinci kilitten etkilenmez.
* **Ters proxy / Cloudflare:** Özel ağdaki proxy'ler otomatik tanınır ve `X-Forwarded-For` sağdan sola okunur. Genel IP'li proxy'leri `TRUSTED_PROXIES` ile (virgülle ayrılmış IP/CIDR), Cloudflare gibi servislerin başlığını `CLIENT_IP_HEADER=CF-Connecting-IP` ile tanımlayın. İkincisini yalnızca proxy'niz bu başlığı her istekte kendisi yazıyorsa kullanın.
* Tüm işlemler CSRF korumalıdır; panel `noindex`, `X-Frame-Options: DENY` ve sıkı CSP gönderir.
* Özellikler: genel bakış ve 14 günlük grafik, kayıt arama/filtreleme/silme, CSV dışa aktarma, hesap ve yönetici yönetimi, aktif oturumları kapatma, bakım araçları.
* **İlk kurulum:** İlk yönetici, sunucudaki gizli ayardan otomatik oluşturulur (herkese açık kayıt formu yoktur):
  * `ADMIN_USER` (varsayılan `admin`) ve `ADMIN_PASSWORD` (veya `PASSWORD`) ortam değişkenleri, **ya da**
  * `results/telemetry_settings.php` içinde `$admin_initial_username` ve `$admin_initial_password_hash`.
* **Klasör adı serbesttir:** `admin/` klasörünü `yonetici/` gibi başka bir adla yayınlayabilirsiniz; tüm yollar göreceli olduğu için değişiklik gerekmez.
* **Parolayı unutursanız:** phpMyAdmin'de `TRUNCATE TABLE speedtest_admins;` çalıştırın ve ilk kurulum ayarını yeniden tanımlayıp paneli yenileyin.
* Eski `results/stats.php` ve `results/sanitycheck.php` kaldırılmıştır; `.htaccess` bu adreslere `404` döndürür.

### 🧙 Kurulum Sihirbazı (cPanel, Plesk, VPS)

1. Dosyaları web klasörüne yükleyin. MySQL/PostgreSQL kullanacaksanız boş veritabanını ve kullanıcısını hosting panelinizde oluşturun.
2. Tarayıcıda `https://siteniz/install.php` adresini açın.
3. Sunucudaki `results/setup_key.php` dosyasını açıp içindeki anahtarı sihirbaza yazın. Bu anahtar, siteyi sizden önce başkasının kurmasını engeller.
4. Veritabanı, yönetici ve site bilgilerini girin. Tablolar otomatik oluşturulur, ayarlar `results/telemetry_settings.local.php` dosyasına yazılır ve sihirbaz kendini kilitler.

Veritabanı `DB_TYPE` ortam değişkeniyle ya da `telemetry_settings.php` düzenlenerek ayarlandıysa sihirbaz açılmaz. Docker imajında sihirbaz yoktur, kurulum ortam değişkenleriyle yapılır.

### 🎛️ Panel Ayarları

* **Ayarlar sekmesi:** saat dilimi, site başlığı, varsayılan dil, gizlilik e-postası, logo, vurgu rengi, IP gizleme, saatlik kayıt sınırı, eski kayıtları otomatik silme ve test sunucuları.
* **Otomatik silme** ayrı bir zamanlanmış görev gerektirmez; site kullanıldıkça günde bir kez çalışır. Hiç ziyaret olmazsa silme bir sonraki ziyarete kalır.
* **Öncelik:** ortam değişkeni → panel → `telemetry_settings.php`. Ortam değişkeniyle belirlenen ayar panelde kilitli görünür.
* **Yedekleme** (Sistem & Bakım): kayıtları, ayarları, sunucuları ve logoyu tek dosyada indirir, geri yükler. Yönetici hesapları dahil değildir. Yeni bir sunucuya taşınırken eski paylaşım bağlantılarının çalışması için `results/idObfuscation_salt.php` dosyasını da kopyalayın.

### ☁️ GitHub Codespaces

1. **`Code` → `Codespaces` → `Create codespace`**
2. PHP 8.6 sunucusu `8080` portunda otomatik başlar. Yönetim paneli için `ADMIN_PASSWORD` tanımlayın (`TELEMETRY` ve veritabanı ayarı gerekir).
3. Manuel başlatma: `bash .devcontainer/start-server.sh`

### 🐳 Docker

```bash
docker build -t speedtest .
docker run -d -p 8080:80 -v speedtest-data:/database -e TELEMETRY=true -e ADMIN_USER=admin -e ADMIN_PASSWORD='uzun-bir-parola' speedtest
# Yönetim paneli: http://localhost:8080/admin/
```

`/database` (kayıtlar, yöneticiler ve ID gizleme anahtarı) `speedtest-data` diskinde kalır; `-v` olmadan konteyner silinince kaybolur.

### ⚙️ Diğer Ayarlar (ortam değişkenleri)

* `TITLE`, `EMAIL`, `REDACT_IP_ADDRESSES`: Site başlığı, gizlilik e-postası ve IP gizleme. Boş bırakılırsa panelden ayarlanır.
* `TIMEZONE` (varsayılan `Europe/Istanbul`): Paneldeki, CSV'deki ve sonuç kartındaki saatler. Veritabanında kayıtlar UTC tutulur.
* `TELEMETRY_RATE_LIMIT` (varsayılan `60`): Bir IP'nin saatte kaydedebileceği sonuç sayısı; `0` sınırı kaldırır.

### 🌍 nginx

`.htaccess` yalnızca Apache'de çalışır. nginx kullanıyorsanız aynı korumayı `server` bloğuna ekleyin:

```nginx
location ~ /(\.user\.ini|\.ht.*|[^/]*\.(sql|sqlite|db)(-wal|-shm|-journal)?|telemetry_settings(\.local.*)?\.php|setup_key\.php|app_settings\.php|idObfuscation_salt\.php|getIP_ipInfo_apikey\.php|admin_(db|backup)\.php)$ { deny all; }
location ~ ^/(\.git|\.github|\.devcontainer|docker|tests)(/|$) { deny all; }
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
  * **Brute-force lockout:** 5 failed logins in 15 minutes lock the IP (HTTP 429); unlock from the panel. 20 failures for one username across all IPs lock that account for 15 minutes, except for IPs that signed in successfully in the last 30 days.
  * **Reverse proxy / Cloudflare:** proxies on private addresses are trusted automatically and `X-Forwarded-For` is read from right to left. List public proxies in `TRUSTED_PROXIES` (comma-separated IPs/CIDRs) and name a provider header with `CLIENT_IP_HEADER=CF-Connecting-IP`, only if your proxy always sets that header itself.
  * CSRF on every action, `noindex`, `X-Frame-Options: DENY`, strict CSP.
  * Dashboard with 14-day chart, record search/filter/delete, CSV export, admin and session management, maintenance tools.
  * First admin is seeded from secret server config (no public signup): `ADMIN_USER` / `ADMIN_PASSWORD` (or `PASSWORD`) environment variables, or `$admin_initial_username` / `$admin_initial_password_hash` in `results/telemetry_settings.php`.
  * The folder can be renamed (for example `yonetici/`) because all paths are relative.
  * Lost password: run `TRUNCATE TABLE speedtest_admins;` in phpMyAdmin and set the initial credentials again.
* **Setup wizard:** upload the files, open `/install.php` and enter the key found in `results/setup_key.php` on the server. It creates the tables, the first admin and `results/telemetry_settings.local.php`, then locks itself. It is not part of the Docker image and stays closed when `DB_TYPE` or `telemetry_settings.php` already configures a database.
* **Panel settings:** time zone, title, language, privacy email, logo, accent color, IP masking, rate limit, automatic deletion of old records and test servers. Environment variables take precedence and lock the matching field.
* **Backup and restore** of records, settings, servers and logo (no admin accounts). Also copy `results/idObfuscation_salt.php` when you move to another server, or old share links stop working.
* Settings: `TIMEZONE` (default `Europe/Istanbul`) for displayed times, `TELEMETRY_RATE_LIMIT` (default `60` results per IP per hour, `0` = unlimited).
* Docker: mount `/database` (`-v speedtest-data:/database`) to keep results, admins and the ID salt.
* nginx ignores `.htaccess`; add the `location` rules from the nginx section above to your `server` block.
* Legacy `results/stats.php` and `results/sanitycheck.php` are removed and answer `404`.

## 📄 Lisans / License

GNU Lesser General Public License v3.0 (LGPLv3) — LibreSpeed (Federico Dossena) tabanlıdır.
