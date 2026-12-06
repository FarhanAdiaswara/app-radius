# app-radius (RadiusOps)

Panel manajemen **FreeRADIUS 3** & **MikroTik (Hotspot + PPPoE)** berbasis **Laravel 13 + Vue 3 + Inertia.js + Tailwind CSS v4** dengan pemantauan sesi realtime (Laravel Reverb), generator & cetak voucher (QR Code + template editor bergaya Mikhmon), serta sinkronisasi profil otomatis ke MikroTik via RouterOS API.

---

## Fitur Utama

- **Dashboard & Monitoring Realtime**
  - Grafik aktivitas sesi harian (`radacct`), ringkasan akun Hotspot & PPPoE, status koneksi FreeRADIUS, dan sesi aktif terbaru.
  - WebSocket realtime via **Laravel Reverb** + `radius:watch-sessions`.
- **Manajemen Router / NAS MikroTik**
  - Kelola NAS FreeRADIUS (`nas` table) sekaligus konfigurasi otomatis `/radius` & `/radius/incoming` (CoA) di MikroTik via RouterOS API.
  - Sinkronisasi otomatis profil sistem ke router baru & pembersihan otomatis saat router dihapus.
- **RADIUS Profiles (Hotspot & PPPoE)**
  - Sinkronisasi ke `radgroupcheck` & `radgroupreply` (`Simultaneous-Use`, `Mikrotik-Rate-Limit`, `Mikrotik-Group`, `Session-Timeout`, `Framed-Pool`, `Acct-Interim-Interval`).
  - Pembuatan profil MikroTik otomatis (`rad-hs-*` / `rad-pppoe-*`), dukungan MAC Cookie Hotspot, serta pilihan IP Pool PPPoE langsung dari MikroTik.
- **Hotspot Vouchers & PPPoE Users**
  - Generate voucher massal per batch, edit user RADIUS, deteksi & bersihkan voucher kedaluwarsa (`Expiration`), dan manajemen pelanggan PPPoE.
  - Cetak voucher dengan **QR Code aktif otomatis**, template editor HTML/CSS (preset Default, Thermal, Small), manajemen logo Hotspot, serta halaman cek status publik (`/status`) yang kompatibel dengan `<iframe>` MikroTik Hotspot.
- **RADIUS Accounting (Online & History)**
  - Pantau sesi online, lihat riwayat accounting, hapus per baris, atau bersihkan riwayat sesi selesai (*Clear History*).
- **Keamanan Hardened**
  - Proteksi brute-force login 2 lapis (per akun+IP & per IP global anti *password spraying*) + route throttling.
  - Sanitasi HTML/CSS anti-XSS pada template editor & print voucher, QR tanpa inline `<script>`, pemblokiran upload SVG, dan HTTP Security Headers.

---

## Auto Install (Ubuntu Server & Debian)

Script `install.sh` otomatis mendeteksi **Ubuntu Server (20.04 / 22.04 / 24.04+)** maupun **Debian (11 / 12 / 13+)** dan memasang seluruh stack:

- **Caddy Web Server** (dukungan Auto HTTPS Let's Encrypt untuk domain publik, HTTP/3, zstd/gzip, serta reverse proxy WebSocket `/app`) + **PHP 8.3 FPM** (beserta seluruh ekstensi yang dibutuhkan)
- **MariaDB** (database panel `radius_app` & database FreeRADIUS `radius` + password acak otomatis)
- **FreeRADIUS 3** (modul SQL MySQL, `read_clients = yes` dari tabel `nas`, validasi `freeradius -CX`)
- **Node.js 22 LTS** & **Composer** (otomatis build aset Vite Vue 3)
- **Systemd Services** untuk realtime WebSocket (`radius-reverb`) & watcher (`radius-watcher`) + cron scheduler
- **Pembuatan Akun Admin via Terminal** — di awal instalasi Anda langsung diminta membuat Nama, Username, Email, dan Password admin, sehingga selesai instalasi tinggal buka browser dan **langsung login**.

### Cara Install (1 Perintah)

Jalankan sebagai `root` atau menggunakan `sudo`:

```bash
curl -fsSL https://raw.githubusercontent.com/FarhanAdiaswara/app-radius/main/install.sh | sudo bash
```

Atau clone terlebih dahulu:

```bash
git clone https://github.com/FarhanAdiaswara/app-radius.git
cd app-radius
sudo bash install.sh
```

> Setelah instalasi selesai, buka `http://<IP-atau-Domain-Server>/login` di browser dan masuk menggunakan akun Administrator yang baru Anda buat di terminal.
> Detail kredensial database tersimpan aman di `/root/.app-radius-credentials.txt` (`chmod 600`).

---

## Perintah Bermanfaat Setelah Instalasi

### Membuat Akun Administrator Tambahan via Terminal

```bash
cd /var/www/app-radius
sudo -u www-data php artisan radius:create-admin
```

### Mengecek Status Layanan

```bash
systemctl status freeradius caddy php8.3-fpm mariadb radius-reverb radius-watcher
```

### Reload FreeRADIUS Setelah Menambah Router / NAS Baru

```bash
sudo systemctl reload freeradius
# atau
sudo systemctl restart freeradius
```

### Update Panel ke Versi Terbaru

```bash
cd /var/www/app-radius
sudo git pull origin main
sudo -u www-data composer install --no-dev --optimize-autoloader
sudo -u www-data php artisan migrate --force
sudo -u www-data npm ci && sudo -u www-data npm run build
sudo -u www-data php artisan optimize
sudo systemctl restart php8.3-fpm radius-reverb radius-watcher
```

---

## Port yang Digunakan

| Port | Protokol | Fungsi |
| :--- | :--- | :--- |
| `80` / `443` | TCP / UDP | Web Panel RadiusOps (Caddy HTTP/HTTPS/HTTP3 + WebSocket proxy `/app`) |
| `1812` | UDP | FreeRADIUS Authentication |
| `1813` | UDP | FreeRADIUS Accounting |
| `3799` | UDP | FreeRADIUS CoA / Disconnect-Message (DM) |

---

## Instalasi Manual (Development / Lokal)

1. Clone repository & salin `.env`:
   ```bash
   git clone https://github.com/FarhanAdiaswara/app-radius.git
   cd app-radius
   cp .env.example .env
   ```
2. Atur koneksi database aplikasi (`DB_*`) dan FreeRADIUS (`RADIUS_DB_*`) di `.env`.
3. Pasang dependency & migrasi:
   ```bash
   composer install
   php artisan key:generate
   php artisan migrate
   php artisan storage:link
   npm install && npm run build
   ```
4. Buat akun administrator + template default:
   ```bash
   php artisan radius:create-admin --seed-defaults
   ```
5. Jalankan server pengembangan:
   ```bash
   php artisan serve
   ```

---

## Lisensi

Proyek ini menggunakan lisensi [MIT](https://opensource.org/licenses/MIT).
