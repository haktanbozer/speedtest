# ⚡ Hız Testi (Modern Speedtest — TR / EN · PHP 8.6)

[![Open in GitHub Codespaces](https://github.com/codespaces/badge.svg)](https://codespaces.new/haktanbozer/speedtest)

Kendi sunucunuzda veya **GitHub Codespaces** bulut ortamında tek tıkla çalıştırabileceğiniz; **Türkçe (birincil)** ve **İngilizce (ikincil)** dil destekli, **PHP 8.6** uyumlu, güvenli ve yüksek performanslı HTML5 İnternet Hız Testi uygulaması.

---

## 🚀 Öne Çıkan Özellikler (TR)

* **Çift Dilli Modern Arayüz (TR / EN):** Varsayılan olarak Türkçe açılır; üst bardan sayfa yenilenmeden anında İngilizce (`EN`) veya Türkçe (`TR`) diline geçilebilir.
* **Canlı Hız Göstergesi ve Dalga Grafiği:** Yüksek DPI Canvas hız kadranı, gerçek zamanlı İndirme/Yükleme grafiği, Tepe (Peak) hız takibi, `Mbps` / `MB/s` birim dönüşümü ve Çoklu / Tekli akış testi modu.
* **Bağlantı Kalitesi Analizi:** Ölçülen hız, ping ve jitter değerlerine göre **4K Yayın**, **Görüntülü Görüşme** ve **Çevrimiçi Oyun** uygunluk derecelendirmesi.
* **Gizlilik ve Güvenlik:** Tek tıkla IP maskeleme (ekran paylaşımı/yayın için), SSRF/IP doğrulama koruması, CSRF korumalı ve `hash_equals` doğrulamalı telemetri yönetim paneli, sıkılaştırılmış CSP ve HTTP güvenlik başlıkları.
* **PHP 8.6 & Optimize Motor:** Monotonik zamanlayıcı (`performance.now()`), `crypto.getRandomValues` tabanlı hızlı yükleme verisi üretimi, Web Worker bellek sızıntısı koruması ve 12 paralel işçili (`PHP_CLI_SERVER_WORKERS=12`) PHP 8.6 Codespaces & Docker altyapısı.

### ☁️ GitHub Codespaces ile Bulutta Çalıştırma

1. Reponun üst kısmındaki **`Code`** → **`Codespaces`** sekmesine tıklayın ve **`Create codespace`** butonuna basın.
2. Konteyner açıldığında **PHP 8.6** sunucusu `8080` portunda otomatik olarak başlar ve önizleme penceresi açılır.
3. Sunucuyu manuel yeniden başlatmak isterseniz terminalde şu komutu çalıştırabilirsiniz:
   ```bash
   bash .devcontainer/start-server.sh
   ```

---

## 🌐 English Overview (EN)

A modernized, hardened, and optimized self-hosted HTML5 Speedtest powered by the open-source LibreSpeed engine, verified on **PHP 8.6**, featuring **Turkish (`TR`)** as primary and **English (`EN`)** as secondary UI language.

### Key Highlights
* **Instant TR / EN Localization & Dark/Light Themes:** Zero external frontend dependencies, responsive glassmorphism UI, `Mbps` / `MB/s` toggle, Multi-Stream vs. Single-Stream diagnostics, IP privacy masking, multi-server selector, and local test history.
* **Security & Stability Hardened:** Strict IP validation (`FILTER_VALIDATE_IP`), SSRF & timeout protection on ISP lookup, non-executable JSON temp caching, CSRF + timing-safe authentication (`hash_equals`) on `results/stats.php`, and strict Content-Security-Policy.
* **Cloud, CI & Docker Ready:** Pre-configured `.devcontainer/` for 1-click **GitHub Codespaces** (`PHP 8.6` with 12 parallel workers), `php:8.6-apache` `Dockerfile`, and automated GitHub Actions E2E verification (PHP 8.6 + Playwright Chromium).

## 📄 Lisans / License

GNU Lesser General Public License v3.0 (LGPLv3) — LibreSpeed (Federico Dossena) tabanlıdır.
