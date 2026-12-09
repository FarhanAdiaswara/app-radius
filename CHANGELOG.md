# Changelog — RadiusOps (app-radius)

## [1.8.0] - 2026-12-08
### Fitur Baru
- **Tombol Reset Filter** otomatis muncul di halaman **Users Hotspot**, **Users PPPoE**, dan **Sesi Aktif RADIUS** saat ada pencarian/profile/batch/status yang sedang aktif untuk mengembalikan semua filter dalam 1 klik.
- **Ubah Profile Masal (by Comment atau Profile)** di halaman **Users Hotspot / Voucher** (`/radius/users`): tombol **Ubah Profile Masal** memungkinkan admin memindahkan ratusan hingga ribuan user sekaligus ke Profile Hotspot RADIUS baru berdasarkan satu/beberapa **Comment** atau **Profile Lama**, lengkap dengan pencarian grup, opsi *hanya voucher belum terpakai (Unused)*, ringkasan jumlah user terdampak, serta sinkronisasi massal otomatis ke tabel FreeRADIUS (`radusergroup` & `Mikrotik-Rate-Limit`).
- **Import User Hotspot dari MikroTik** di halaman **Users Hotspot / Voucher** (`/radius/users`): tarik daftar `/ip/hotspot/user` langsung dari Router MikroTik via API **tanpa batas maksimal jumlah user** dan **tidak otomatis mencentang semua user** — admin bisa **memilih cepat per Comment** (multi-select chip + filter pencarian comment, termasuk grup *Tanpa Comment*) atau per user, lengkap dengan deteksi duplikat & status terpakai, **pemetaan per-profile MikroTik → Profile baru di RADIUS** (plus opsi terapkan 1 profile ke semua), sync bulk otomatis ke FreeRADIUS, serta opsi hapus user lokal di MikroTik setelah berhasil diimpor.
- **Bagikan ke WhatsApp** untuk **voucher satuan** (tombol langsung di setiap baris & modal QR Code) maupun **batch voucher** (hingga 50 voucher belum terpakai sekaligus untuk reseller/pelanggan), lengkap dengan auto-format nomor `08xx → 628xx`, preview pesan siap edit, opsi link login otomatis & harga, tombol **Salin Pesan**, serta **Kirim via WhatsApp**.
### Perbaikan
- **Dukungan Penuh Cloudflare Tunnel & Reverse Proxy untuk WebSocket Reverb (`wss://`) & Redirect SPA Inertia**: Menambahkan middleware `TrustCloudflareScheme` (`bootstrap/app.php`) yang membaca `CF-Visitor` / `Origin` / `APP_URL` sehingga seluruh redirect POST/PUT/DELETE Inertia (login, logout, tambah/edit profile, dll.) tetap mengembalikan `Location: https://...` tanpa perlu reload meskipun Caddy lokal menimpa `X-Forwarded-Proto` menjadi `http`, menambahkan `trusted_proxies static private_ranges` di Caddyfile `install.sh`, serta memaksa `wss://` + keepalive 30 detik di `echo.js`.
- **Perbaikan Gagal Ubah Profile Masal**: Mengganti validasi `required_if` menjadi `exclude_unless` pada `VoucherController::bulkUpdateProfile()` (sehingga array kosong dari mode tidak aktif tidak memicu error validasi `min:1`) serta menampilkan pesan error toast di `Users.vue`.
- **Perbaikan Status Voucher Terpakai Masih `Unused` & Auto-Expire Sistem**:
  - Menambahkan deteksi login pertama dari **`radpostauth` (`Access-Accept`)** di samping `radacct` melalui `VoucherExpirationService`, sehingga voucher yang sudah dipakai langsung berubah menjadi `Exp: ...` / `Expired` (dan tidak lagi `Unused`) meski accounting MikroTik telat/terlewat.
  - Fallback otomatis ke `validity` milik `ServicePackage` apabila kolom `validity` voucher kosong, serta memperluas parser `validityToSeconds()` agar mendukung format Indonesia & jam (`5 jam`, `5j`, `05:00:00`, `30 menit`, `1 hari`, `1 minggu`, `1 bulan`, `1d12h`).
  - Memperbaiki `config/app.php` agar menghormati `APP_TIMEZONE` dan menyelaraskan jam FreeRADIUS/MariaDB (`SELECT NOW()`) terhadap timezone aplikasi agar tidak ada selisih 7 jam.
  - Menampilkan waktu expire (`Exp: ...`) di samping badge `Online` untuk user yang sedang aktif, otomatis men-stamp atribut `Expiration` ke `radcheck`, serta menjadwalkan **`radius:check-expired`** otomatis tiap 1 menit di scheduler & tiap 30 detik di daemon `radius:watch-sessions` agar voucher expired langsung diputus dan dihapus otomatis oleh sistem.
- **Hapus Limit Tampilan 500 User di Halaman Users Hotspot (`/radius/users`)**: Sebelumnya `VoucherController::index()`, `syncRadius()`, dan `print()` membatasi query ke `limit(500)`, sehingga saat mengimpor ribuan user (mis. 2.000 user) hanya 500 baris yang tampil di tabel meskipun seluruh data sudah masuk database & FreeRADIUS. Kini seluruh limit 500 dihapus serta query hapus batch & deteksi terpakai di-chunk per 500 agar aman untuk ribuan user.
- Perbaikan tampilan dropdown **Semua Profile PPPoE** (`AppSelect` & `PppoeUsers.vue`) agar badge *rate-limit* panjang tidak mengimpit nama profil.

## [1.7.1] - 2026-12-08
### Perbaikan
- **Perbaikan Error Restore Backup (`AppSetting::flushCache()`)**: Mengubah pemanggilan di `BackupRestoreService` menjadi `AppSetting::forgetCache()` (plus menambahkan alias `flushCache()` di model `AppSetting`) dan memperketat assertion `BackupRestoreTest`.
- **Perbaikan HTTP 502 Bad Gateway pada Instalasi VM Baru (`install.sh` & `update.sh`)**: Menambahkan pembuatan folder `/etc/wireguard` & `/etc/ppp` serta prefix `-` (`ReadWritePaths=-/etc/wireguard -/etc/ppp -/etc/systemd/system`) + auto-fallback pada drop-in systemd `php8.3-fpm` agar tidak pernah gagal start (`status=226/NAMESPACE`) di VM/LXC baru.
- **Auto-Rekonsiliasi Sesi Hotspot/PPPoE Putus (`SessionReconcilerService`)**: Sesi di **Sesi Aktif RADIUS** (`radacct`) kini otomatis dicocokkan dengan `/ip/hotspot/active` & `/ppp/active` MikroTik setiap 10 detik (via daemon `radius:watch-sessions`, halaman Sesi Aktif, dan scheduler `radius:reconcile-sessions`). Jika perangkat pindah Wi-Fi atau terputus di MikroTik namun paket UDP `Accounting-Stop` tidak sampai ke FreeRADIUS, sesi otomatis ditutup (`Lost-Carrier`) dan langsung hilang dari daftar Sesi Aktif secara realtime.
- **Deteksi Roaming MAC Duplikat**: Jika perangkat dengan username & MAC yang sama berpindah antar router Wi-Fi, sesi lama otomatis ditutup (`User-Request`) sehingga tidak muncul ganda.
- **Hardening Konfigurasi Hotspot MikroTik**: Push RADIUS & script VPN cabang kini otomatis mengaktifkan `radius-accounting=yes`, `radius-interim-update=00:01:00`, dan mengatur `keepalive-timeout=00:01:00` bila sebelumnya diset `none` agar MikroTik segera memutus HP yang pindah Wi-Fi.

## [1.7.0] - 2026-12-08
### Fitur Baru
- **Monitoring Resource Server / VM (CPU, RAM, Disk, Swap)** secara live di halaman **Dashboard** (`/dashboard`) dengan pembaruan otomatis tiap 5 detik (otomatis jeda saat tab tidak aktif, bisa di-pause/refresh manual), indikator status kesehatan (*Normal / Tinggi / Kritis*), informasi Hostname, OS, PHP, dan Uptime.
- Pembacaan metrik murni PHP langsung dari `/proc/*` & cgroup v2 (`SystemMetricsService`, tanpa subprocess shell) sehingga ringan (<5 ms) dan akurat baik di **VM Linux penuh** maupun **Proxmox LXC container**.

## [1.6.4] - 2026-12-08
### Perbaikan & Keamanan
- Perbaikan **CSRF token mismatch (419)** setelah login / ganti password di mode SPA Inertia pada seluruh tombol aksi berbasis `fetch()` (**Clear History**, **Hapus baris History**, **Kick User**, **Test MikroTik API**, **Connect/Disconnect VPN VM**, **Inspect & Download Backup**, **Cek/Apply Update**, dan **Realtime Echo**):
  - Helper terpusat `resources/js/Utils/csrf.js` kini memprioritaskan cookie `XSRF-TOKEN` (`X-XSRF-TOKEN`) yang selalu diperbarui Laravel di setiap respons.
  - Middleware `HandleInertiaRequests` membagikan `csrf_token` terbaru dan `resources/js/app.js` otomatis menyinkronkan `<meta name="csrf-token">` di setiap navigasi SPA.
- Penambahan pengujian keamanan QC di `SecurityHardeningTest` (rotasi CSRF pasca-login, proteksi autentikasi seluruh endpoint sensitif, serta verifikasi nol kebocoran password/private key di halaman NAS & VPN Hub).

## [1.6.3] - 2026-12-07
### Keamanan
- Pengetatan validasi `public_host` & `subnet` pada konfigurasi **VPN Hub CHR** (`VpnController`) dan parser JSON di `vpn-tunnel.sh` untuk mencegah injeksi baris konfigurasi WireGuard / systemd.
- Proteksi **CSV Formula Injection** pada ekspor CSV Voucher Hotspot & Pelanggan PPPoE.
- Pengetatan endpoint publik `/status` agar permintaan tanpa login tidak dapat memicu scan API MikroTik (*DoS amplification*), validasi ketat `host` / `radius_server_ip` di Router & NAS, serta regenerasi sesi saat admin mengganti password.
### Optimasi
- Caching status tunnel VM (`15d`) & pengecekan izin sudoers (`5 menit`) serta penghapusan 10 query port tak terpakai di `/radius/vpn` — waktu muat halaman VPN Hub turun dari ~2 detik menjadi instan (<30 ms).
- Perbaikan **MikroTik Offline Circuit-Breaker** (`MikrotikProfileSyncService`): koneksi ke router yang sedang offline kini hanya dicoba 1× (bukan 3× berturut-turut) dan di-backoff sementara 20 detik, serta pengetatan timeout koneksi `radius` DB (2 detik) agar halaman profil/NAS tetap responsif walau ada router cabang sedang mati.
- Jeda otomatis background polling VPN saat tab browser tidak aktif (`document.hidden`).

## [1.6.2] - 2026-12-07
### Penyempurnaan
- **Script MikroTik Cabang Bersih & Auto-Push Profil by System**: Blok pembuatan profil (`# 4. Otomatis buat Profile...`) dihapus dari script copy-paste agar script fokus ke VPN + RADIUS saja. Begitu VPN cabang aktif setelah script di-paste, sistem otomatis mendeteksi koneksi via API (live watcher di panel + background scheduler `vpn:sync-pending-profiles` tiap menit) lalu langsung melakukan push seluruh profil Hotspot/PPPoE secara otomatis.

## [1.6.1] - 2026-12-07
### Penyempurnaan
- **Alokasi Sistem 100% Otomatis**: IP VPN statis dan **Port Publik CHR acak** (`20000–59999`) kini ditetapkan sepenuhnya oleh sistem (tanpa input manual) agar bebas bentrok IP maupun port serta lebih aman dari port scanner.
- **Edit Lengkap di Semua Tab VPN Hub**: Tombol **Edit** untuk Router Cabang RADIUS (sinkron otomatis ke CHR & Router/NAS), Akun VPN Remote Mandiri (termasuk ganti username/password PPP tanpa meninggalkan secret lama di CHR), dan Rule Remote Port / DST-NAT dengan IP VPN & Port Publik CHR tetap terkunci otomatis.
- **Tata Letak Profesional VPN Hub**: Header ringkas, 4 kartu KPI, panel konfigurasi & WireGuard Public Keys CHR yang dapat dilipat (*collapsible*), modal bernomor 2 kolom yang sejajar rapi, serta **pencarian & pagination persisten** (`TablePagination`) di ketiga tab (*Router Cabang*, *VPN Remote*, *Remote Ports*).

## [1.6.0] - 2026-12-07
### Fitur Baru
- **Manajemen VPN Remote Mandiri** di halaman **VPN Hub CHR** (`/radius/vpn`): buat akun VPN non-RADIUS (WireGuard / L2TP / SSTP) untuk akses remote Winbox, WebFig, API, SSH, atau port custom tanpa terdaftar ke FreeRADIUS.
- **Manajemen Remote Ports / DST-NAT CHR**: tambah, aktifkan/nonaktifkan, hapus, dan salin alamat publik `host:port` DST-NAT secara otomatis di MikroTik CHR (preset cepat **Winbox `8291`**, **WebFig `80`**, **API `8728`**, **SSH `22`**, maupun **Custom Port**) baik untuk router cabang RADIUS maupun akun VPN Remote Mandiri.
- Alokasi port publik CHR otomatis mulai `18000+` bebas bentrok (`18291+` Winbox, `18080+` WebFig, `18701+` API, `18022+` SSH, `18500+` Custom) + dukungan integrasi `vpn_port_forwards` di **Backup & Restore**.
### Perbaikan
- Perbaikan pembersihan otomatis VPN saat menghapus router cabang di **VPN Hub CHR**: kini menggunakan one-shot `/system/scheduler` 2 detik yang berjalan lokal di MikroTik cabang (lalu menghapus dirinya sendiri), sehingga selain route statis, interface VPN (`wg-radiusops` / `l2tp-radiusops` / `sstp-radiusops`), WireGuard peers, dan IP VPN ikut terhapus tuntas tanpa terputus di tengah jalan.

## [1.5.0] - 2026-12-07
### Fitur Baru
- Modul **VPN Hub MikroTik CHR** (`/radius/vpn`) untuk menghubungkan server FreeRADIUS lokal ke MikroTik cabang lintas jaringan / beda ISP melalui MikroTik CHR IP Publik.
- Mendukung **WireGuard (RouterOS v7)** sekaligus **L2TP & SSTP (RouterOS v6 & v7)** — lengkap dengan generator pasangan kunci Curve25519 otomatis, pembuatan **PPP Profile VPN khusus** di CHR (tanpa mengubah profile VPN yang sudah ada), **auto DST-NAT API** (`18701`, `18702`, ...) + SRCNAT Masquerade di CHR, auto-connect tunnel di VM Ubuntu/Debian (`vpn-tunnel.sh`), pendaftaran otomatis ke **Router & NAS**, dan generator **Script MikroTik 1× copy-paste**.
- Integrasi data `vpn_hubs` & `vpn_peers` ke dalam **Backup & Restore** portabel lintas VM.
- Favicon SVG, ICO, dan Apple Touch Icon khas RadiusOps.

## [1.4.0] - 2026-12-07
### Fitur Baru
- Halaman **Changelog & Update Aplikasi** (`/radius/updates`) lengkap dengan pengecekan versi terbaru dari GitHub, daftar commit masuk, serta tombol **Update Sekarang** dengan live log progres.
- Script `update.sh` untuk update otomatis satu perintah di Ubuntu Server & Debian (git pull, composer, build Vite Linux, migrate, optimize, dan restart service).
- Fitur **Backup & Restore (Migrasi VM)** (`/radius/backup`) dalam 1 file `.json.gz` portabel lintas VM/APP_KEY (DB Panel, DB FreeRADIUS, file Logo, opsi IP VM baru & push ke MikroTik).
### Optimasi
- Penambahan Inertia `prefetch` (cache 30 detik) pada seluruh menu sidebar & kartu akses cepat Dashboard agar perpindahan halaman instan.
- Caching snapshot NAS (`30d`), statistik Dashboard (`15d`), katalog MikroTik (`5 menit`), serta konfigurasi PHP OPcache di `install.sh`.
- Pembersihan 5 tabel & kode tidak terpakai (`invoices`, `password_reset_tokens`, `jobs`, `job_batches`, `failed_jobs`) serta penambahan composite index pada `vouchers`, `pppoe_users`, dan `radcheck`.
### Perbaikan
- Perbaikan posisi scroll sidebar agar tidak kembali ke atas saat membuka menu bawah (seperti **QR Code Login** & **Backup & Restore**) dan item aktif selalu terlihat utuh.
- Perbaikan WebSocket **Realtime Reverb** di production belakang Caddy agar browser menyambung ke host/port publik (bukan `127.0.0.1:8080`).

## [1.3.0] - 2026-12-06
### Fitur Baru
- Auto-installer `install.sh` untuk **Ubuntu Server & Debian** menggunakan **Caddy Web Server** (dukungan Auto HTTPS Let's Encrypt), PHP 8.3 FPM, MariaDB, FreeRADIUS 3, Reverb, serta pembuatan akun admin interaktif via terminal (`php artisan radius:create-admin`).
- Auto-reload FreeRADIUS otomatis saat Router/NAS ditambah, diubah, atau dihapus di panel.
### Perbaikan
- Blokir penghapusan RADIUS Profile yang masih digunakan oleh voucher Hotspot, user PPPoE, atau `radusergroup`.
- Penempatan otomatis entry `/radius` MikroTik ke posisi paling atas (`place-before` / `move`).
- Sinkronisasi `use-radius` Hotspot & PPP AAA sesuai pilihan layanan (`hotspot`, `pppoe`, `both`) dan reset penuh ke pengaturan awal saat router dihapus (dukungan RouterOS v6 & v7).

## [1.2.0] - 2026-12-06
### Keamanan
- Proteksi brute-force login 2 lapis (per akun+IP dengan decay progresif & per IP global anti password-spraying) + route throttle.
- Sanitasi HTML/CSS anti-XSS (`TemplateSanitizer`) pada template editor & cetak voucher, penghapusan inline `<script>` QR, pemblokiran upload SVG, dan HTTP Security Headers middleware.
### Fitur Baru
- Fitur **RADIUS Accounting History** (tab Online & History, hapus per baris, dan *Clear History*).
- Desain ulang halaman **Dashboard** bergaya kartu modern dengan grafik sesi 14 hari & donat statistik akun.

## [1.1.0] - 2026-12-05
### Fitur Baru
- Sinkronisasi profil sistem MikroTik otomatis (`rad-hs-*` / `rad-pppoe-*`) saat menambah/menghapus profil maupun router baru, pemilih IP Pool PPPoE, dan dukungan MAC Cookie Hotspot.
- Cetak voucher dengan **QR Code otomatis ON**, edit user RADIUS, modal responsif (`AppModal`), dropdown custom (`AppSelect`), dan pagination persisten.
### Optimasi
- Eliminasi query N+1 dengan `Model::preventLazyLoading`, bulk insert/delete/upsert, lazy code-splitting Vite, dan penambahan index performa database.
