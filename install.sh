#!/usr/bin/env bash
# ==============================================================================
# RadiusOps (app-radius) — Auto Installer Panel + Caddy + FreeRADIUS 3
# Support: Ubuntu Server (20.04 / 22.04 / 24.04+) & Debian (11 / 12 / 13+)
# Repo   : https://github.com/FarhanAdiaswara/app-radius
# ==============================================================================

set -euo pipefail

REPO_URL="${REPO_URL:-https://github.com/FarhanAdiaswara/app-radius.git}"
REPO_BRANCH="${REPO_BRANCH:-main}"
CRED_FILE="/root/.app-radius-credentials.txt"

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

log_info()    { echo -e "${CYAN}[INFO]${NC} $*"; }
log_ok()      { echo -e "${GREEN}[OK]${NC} $*"; }
log_warn()    { echo -e "${YELLOW}[WARN]${NC} $*"; }
log_err()     { echo -e "${RED}[ERROR]${NC} $*" >&2; }
log_section() { echo -e "\n${BOLD}${CYAN}==> $*${NC}"; }

die() {
    log_err "$*"
    exit 1
}

gen_secret() {
    local len="${1:-24}"
    openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c "$len"
}

is_ip_or_local_host() {
    local h="$1"
    # IPv4, IPv6, localhost, or private/local TLDs
    if [[ "$h" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || [[ "$h" == *:* ]] || [[ "$h" == "localhost" ]]; then
        return 0
    fi
    if [[ "$h" != *.* ]] || [[ "$h" =~ \.(local|lan|internal|home|test|localhost)$ ]]; then
        return 0
    fi
    return 1
}

prompt_tty() {
    local prompt_text="$1"
    local default_val="${2:-}"
    local result=""

    if [[ -n "$default_val" ]]; then
        read -rp "${prompt_text} [${default_val}]: " result </dev/tty
        echo "${result:-$default_val}"
    else
        read -rp "${prompt_text}: " result </dev/tty
        echo "$result"
    fi
}

prompt_secret_tty() {
    local prompt_text="$1"
    local result=""
    read -srp "${prompt_text}: " result </dev/tty
    echo "" >/dev/tty
    echo "$result"
}

# ==============================================================================
# 1. Pre-flight Checks (Root & OS Detection)
# ==============================================================================
if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
    die "Script ini harus dijalankan sebagai root. Gunakan: sudo bash install.sh"
fi

if [[ ! -r /dev/tty ]]; then
    die "Terminal interaktif (/dev/tty) tidak tersedia untuk membuat akun admin."
fi

if [[ ! -f /etc/os-release ]]; then
    die "File /etc/os-release tidak ditemukan. OS tidak didukung."
fi

# shellcheck disable=SC1091
source /etc/os-release

OS_ID="${ID,,}"
OS_CODENAME="${VERSION_CODENAME:-}"
OS_VERSION="${VERSION_ID:-}"
OS_PRETTY="${PRETTY_NAME:-$OS_ID $OS_VERSION}"

if [[ "$OS_ID" != "ubuntu" && "$OS_ID" != "debian" ]]; then
    die "OS terdeteksi: ${OS_PRETTY}. Script ini hanya mendukung Ubuntu Server dan Debian."
fi

clear >/dev/tty 2>/dev/null || true
echo -e "${BOLD}${CYAN}"
echo "======================================================================"
echo "     RadiusOps (app-radius) — Auto Installer Caddy & FreeRADIUS 3     "
echo "======================================================================"
echo -e "${NC}"
log_info "Sistem terdeteksi : ${BOLD}${OS_PRETTY}${NC} (${OS_ID} / ${OS_CODENAME:-unknown})"

# Detect primary IPv4
SERVER_IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
SERVER_IP="${SERVER_IP:-127.0.0.1}"

# ==============================================================================
# 2. Interactive Configuration & Admin Account Setup
# ==============================================================================
log_section "1/9 Konfigurasi Server, Caddy & Akun Administrator"

INSTALL_DIR="$(prompt_tty "Direktori instalasi panel" "/var/www/app-radius")"
SERVER_HOST="$(prompt_tty "Domain atau IP server untuk akses browser" "$SERVER_IP")"

ENABLE_HTTPS="n"
HTTP_PORT="80"
if ! is_ip_or_local_host "$SERVER_HOST"; then
    HTTPS_ANS="$(prompt_tty "Aktifkan Auto HTTPS Let's Encrypt via Caddy? (y/n)" "y")"
    if [[ "${HTTPS_ANS,,}" == "y" || "${HTTPS_ANS,,}" == "yes" ]]; then
        ENABLE_HTTPS="y"
    fi
fi

if [[ "$ENABLE_HTTPS" == "y" ]]; then
    CADDY_SITE_ADDR="${SERVER_HOST}"
    APP_URL="https://${SERVER_HOST}"
    REVERB_CLIENT_PORT="443"
    REVERB_CLIENT_SCHEME="https"
else
    HTTP_PORT="$(prompt_tty "Port HTTP Caddy" "80")"
    while ! [[ "$HTTP_PORT" =~ ^[0-9]+$ ]] || (( HTTP_PORT < 1 || HTTP_PORT > 65535 )); do
        log_warn "Port harus berupa angka 1–65535."
        HTTP_PORT="$(prompt_tty "Port HTTP Caddy" "80")"
    done

    CADDY_SITE_ADDR=":${HTTP_PORT}"
    if [[ "$HTTP_PORT" == "80" ]]; then
        APP_URL="http://${SERVER_HOST}"
    else
        APP_URL="http://${SERVER_HOST}:${HTTP_PORT}"
    fi
    REVERB_CLIENT_PORT="${HTTP_PORT}"
    REVERB_CLIENT_SCHEME="http"
fi

APP_TIMEZONE="$(prompt_tty "Timezone aplikasi" "Asia/Jakarta")"

echo ""
echo -e "${BOLD}Buat Akun Administrator (digunakan untuk login pertama kali di browser):${NC}"

ADMIN_NAME="$(prompt_tty "  Nama Lengkap" "Administrator")"
while [[ -z "${ADMIN_NAME// }" ]]; do
    log_warn "Nama lengkap tidak boleh kosong."
    ADMIN_NAME="$(prompt_tty "  Nama Lengkap" "Administrator")"
done

ADMIN_USER=""
while true; do
    ADMIN_USER="$(prompt_tty "  Username Login (huruf/angka/._-)" "admin")"
    if [[ "$ADMIN_USER" =~ ^[A-Za-z0-9._-]{3,50}$ ]]; then
        break
    fi
    log_warn "Username harus 3–50 karakter (huruf, angka, titik, underscore, atau strip)."
done

ADMIN_EMAIL=""
while true; do
    ADMIN_EMAIL="$(prompt_tty "  Email Admin" "${ADMIN_USER}@radius.local")"
    if [[ "$ADMIN_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]; then
        break
    fi
    log_warn "Format email tidak valid."
done

ADMIN_PASS=""
while true; do
    PASS1="$(prompt_secret_tty "  Password Admin (min. 8 karakter)")"
    if (( ${#PASS1} < 8 )); then
        log_warn "Password minimal 8 karakter."
        continue
    fi
    PASS2="$(prompt_secret_tty "  Konfirmasi Password Admin")"
    if [[ "$PASS1" != "$PASS2" ]]; then
        log_warn "Konfirmasi password tidak cocok. Silakan ulangi."
        continue
    fi
    ADMIN_PASS="$PASS1"
    break
done

# Database credentials (auto-generated strong random passwords)
APP_DB_NAME="radius_app"
APP_DB_USER="radius_app"
APP_DB_PASS="$(gen_secret 24)"

RAD_DB_NAME="radius"
RAD_DB_USER="radius"
RAD_DB_PASS="$(gen_secret 24)"

REVERB_APP_ID="radiusops-$(gen_secret 6)"
REVERB_APP_KEY="$(gen_secret 20)"
REVERB_APP_SECRET="$(gen_secret 32)"

echo ""
echo -e "${BOLD}Ringkasan Instalasi:${NC}"
echo "  OS              : ${OS_PRETTY}"
echo "  Web Server      : Caddy (${CADDY_SITE_ADDR})"
echo "  Auto HTTPS      : $( [[ "$ENABLE_HTTPS" == "y" ]] && echo "Aktif (Let's Encrypt)" || echo "Nonaktif (HTTP)" )"
echo "  Direktori       : ${INSTALL_DIR}"
echo "  Panel URL       : ${APP_URL}"
echo "  Timezone        : ${APP_TIMEZONE}"
echo "  Admin Username  : ${ADMIN_USER}"
echo "  Admin Email     : ${ADMIN_EMAIL}"
echo "  DB Panel        : ${APP_DB_NAME} (user: ${APP_DB_USER})"
echo "  DB FreeRADIUS   : ${RAD_DB_NAME} (user: ${RAD_DB_USER})"
echo ""
CONFIRM="$(prompt_tty "Lanjutkan instalasi sekarang? (y/n)" "y")"
if [[ "${CONFIRM,,}" != "y" && "${CONFIRM,,}" != "yes" ]]; then
    log_warn "Instalasi dibatalkan oleh pengguna."
    exit 0
fi

# ==============================================================================
# 3. Install Base Packages, PHP 8.3, Node.js 22, Composer, Caddy, MariaDB, FreeRADIUS
# ==============================================================================
log_section "2/9 Memperbarui Repository & Paket Dasar"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y \
    curl wget git unzip sudo ca-certificates gnupg lsb-release \
    apt-transport-https debian-keyring debian-archive-keyring \
    openssl python3 cron
apt-get install -y --no-install-recommends wireguard-tools iproute2

if [[ -z "$OS_CODENAME" ]]; then
    OS_CODENAME="$(lsb_release -sc)"
fi

log_section "3/9 Memasang PHP 8.3 (${OS_ID^} ${OS_CODENAME})"
if [[ "$OS_ID" == "ubuntu" ]]; then
    apt-get install -y software-properties-common
    if ! apt-cache show php8.3-fpm >/dev/null 2>&1; then
        add-apt-repository -y ppa:ondrej/php
        apt-get update -y
    fi
elif [[ "$OS_ID" == "debian" ]]; then
    if ! apt-cache show php8.3-fpm >/dev/null 2>&1; then
        mkdir -p /etc/apt/keyrings
        curl -fsSL https://packages.sury.org/php/apt.gpg -o /etc/apt/keyrings/sury-php.gpg
        chmod 644 /etc/apt/keyrings/sury-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/sury-php.gpg] https://packages.sury.org/php/ ${OS_CODENAME} main" \
            > /etc/apt/sources.list.d/sury-php.list
        apt-get update -y
    fi
fi

apt-get install -y \
    php8.3-fpm php8.3-cli php8.3-common php8.3-mysql \
    php8.3-xml php8.3-curl php8.3-mbstring php8.3-zip \
    php8.3-bcmath php8.3-intl php8.3-gd php8.3-sockets php8.3-sqlite3

if command -v update-alternatives >/dev/null 2>&1 && [[ -x /usr/bin/php8.3 ]]; then
    update-alternatives --set php /usr/bin/php8.3 >/dev/null 2>&1 || true
fi
log_ok "PHP $(php -r 'echo PHP_VERSION;') terpasang."

log_section "4/9 Memasang Node.js 22, Composer, Caddy, MariaDB & FreeRADIUS"
NEED_NODE=true
if command -v node >/dev/null 2>&1; then
    NODE_MAJOR="$(node -v | sed -E 's/^v([0-9]+).*/\1/')"
    if (( NODE_MAJOR >= 20 )); then
        NEED_NODE=false
        log_ok "Node.js $(node -v) sudah terpasang."
    fi
fi
if [[ "$NEED_NODE" == true ]]; then
    curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
    apt-get install -y nodejs
    log_ok "Node.js $(node -v) terpasang."
fi

if ! command -v composer >/dev/null 2>&1; then
    EXPECTED_CHECKSUM="$(curl -fsSL https://composer.github.io/installer.sig)"
    php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
    ACTUAL_CHECKSUM="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    if [[ "$EXPECTED_CHECKSUM" != "$ACTUAL_CHECKSUM" ]]; then
        rm -f /tmp/composer-setup.php
        die "Checksum Composer installer tidak cocok!"
    fi
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f /tmp/composer-setup.php
fi
log_ok "Composer $(composer --version --no-ansi | awk '{print $3}') siap."

# Install Caddy from official repository (supports Ubuntu & Debian)
if ! command -v caddy >/dev/null 2>&1; then
    mkdir -p /usr/share/keyrings
    curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' \
        | gpg --dearmor --yes -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
    curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' \
        > /etc/apt/sources.list.d/caddy-stable.list
    chmod o+r /usr/share/keyrings/caddy-stable-archive-keyring.gpg /etc/apt/sources.list.d/caddy-stable.list
    apt-get update -y
fi

apt-get install -y \
    caddy mariadb-server mariadb-client \
    freeradius freeradius-mysql freeradius-utils

log_ok "Caddy $(caddy version | awk '{print $1}') terpasang."

# Stop conflicting web servers if pre-installed on VPS image
for svc in apache2 nginx; do
    if systemctl is-active --quiet "$svc" 2>/dev/null; then
        log_warn "Menghentikan web server bawaan (${svc}) agar port tidak bentrok dengan Caddy..."
        systemctl stop "$svc" || true
        systemctl disable "$svc" || true
    fi
done

# PHP-FPM upload limits & OPcache tuning for fast page transitions
cat > /etc/php/8.3/fpm/conf.d/99-app-radius.ini <<'EOF'
upload_max_filesize = 64M
post_max_size = 64M
memory_limit = 256M
max_execution_time = 120
opcache.enable = 1
opcache.memory_consumption = 128
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 10000
opcache.revalidate_freq = 2
EOF

systemctl enable --now mariadb
systemctl enable --now php8.3-fpm

# ==============================================================================
# 4. Configure MariaDB Databases & FreeRADIUS Schema
# ==============================================================================
log_section "5/9 Konfigurasi Database MariaDB (Panel & FreeRADIUS)"

mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${APP_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS \`${RAD_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS '${APP_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${APP_DB_PASS}';
CREATE USER IF NOT EXISTS '${APP_DB_USER}'@'localhost' IDENTIFIED BY '${APP_DB_PASS}';
ALTER USER '${APP_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${APP_DB_PASS}';
ALTER USER '${APP_DB_USER}'@'localhost' IDENTIFIED BY '${APP_DB_PASS}';
GRANT ALL PRIVILEGES ON \`${APP_DB_NAME}\`.* TO '${APP_DB_USER}'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`${APP_DB_NAME}\`.* TO '${APP_DB_USER}'@'localhost';

CREATE USER IF NOT EXISTS '${RAD_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${RAD_DB_PASS}';
CREATE USER IF NOT EXISTS '${RAD_DB_USER}'@'localhost' IDENTIFIED BY '${RAD_DB_PASS}';
ALTER USER '${RAD_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${RAD_DB_PASS}';
ALTER USER '${RAD_DB_USER}'@'localhost' IDENTIFIED BY '${RAD_DB_PASS}';
GRANT ALL PRIVILEGES ON \`${RAD_DB_NAME}\`.* TO '${RAD_DB_USER}'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`${RAD_DB_NAME}\`.* TO '${RAD_DB_USER}'@'localhost';

FLUSH PRIVILEGES;
SQL

# Detect FreeRADIUS config directory
if [[ -d /etc/freeradius/3.0 ]]; then
    FR_DIR="/etc/freeradius/3.0"
elif [[ -d /etc/freeradius ]]; then
    FR_DIR="/etc/freeradius"
else
    die "Direktori konfigurasi FreeRADIUS tidak ditemukan."
fi

FR_SCHEMA="${FR_DIR}/mods-config/sql/main/mysql/schema.sql"
if [[ ! -f "$FR_SCHEMA" ]]; then
    die "Schema SQL FreeRADIUS tidak ditemukan di ${FR_SCHEMA}."
fi

HAS_RADCHECK="$(mysql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${RAD_DB_NAME}' AND table_name='radcheck';")"
if [[ "$HAS_RADCHECK" == "0" ]]; then
    mysql "${RAD_DB_NAME}" < "$FR_SCHEMA"
    log_ok "Schema SQL FreeRADIUS berhasil diimpor ke database '${RAD_DB_NAME}'."
else
    log_info "Tabel FreeRADIUS sudah ada di '${RAD_DB_NAME}', skip impor schema."
fi

# Add helpful FreeRADIUS performance index on radcheck(attribute) if not present
HAS_RADCHECK_ATTR_IDX="$(mysql -N -B -e "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema='${RAD_DB_NAME}' AND table_name='radcheck' AND index_name='idx_radcheck_attribute';")"
if [[ "$HAS_RADCHECK_ATTR_IDX" == "0" ]]; then
    mysql "${RAD_DB_NAME}" -e "CREATE INDEX idx_radcheck_attribute ON radcheck (attribute);" || true
fi

# ==============================================================================
# 5. Configure FreeRADIUS SQL Module, NAS Clients & Sites
# ==============================================================================
log_section "6/9 Konfigurasi FreeRADIUS 3 (SQL + Dynamic NAS + Accounting)"

FR_USER="freerad"
FR_GROUP="freerad"
if ! id -u "$FR_USER" >/dev/null 2>&1; then
    FR_USER="root"
    FR_GROUP="root"
fi

# Backup original configs once
for f in "mods-available/sql" "sites-available/default" "sites-available/inner-tunnel"; do
    if [[ -f "${FR_DIR}/${f}" && ! -f "${FR_DIR}/${f}.bak.orig" ]]; then
        cp -a "${FR_DIR}/${f}" "${FR_DIR}/${f}.bak.orig"
    fi
done

cat > "${FR_DIR}/mods-available/sql" <<EOF
sql {
    driver = "rlm_sql_mysql"
    dialect = "mysql"

    server = "127.0.0.1"
    port = 3306
    login = "${RAD_DB_USER}"
    password = "${RAD_DB_PASS}"
    radius_db = "${RAD_DB_NAME}"

    acct_table1 = "radacct"
    acct_table2 = "radacct"
    postauth_table = "radpostauth"
    authcheck_table = "radcheck"
    groupcheck_table = "radgroupcheck"
    authreply_table = "radreply"
    groupreply_table = "radgroupreply"
    usergroup_table = "radusergroup"

    delete_stale_sessions = yes

    pool {
        start = \${thread[pool].start_servers}
        min = \${thread[pool].min_spare_servers}
        max = \${thread[pool].max_servers}
        spare = \${thread[pool].max_spare_servers}
        uses = 0
        retry_delay = 30
        lifetime = 0
        idle_timeout = 60
    }

    read_clients = yes
    client_table = "nas"

    group_attribute = "SQL-Group"

    \$INCLUDE \${modconfdir}/\${.:name}/main/\${dialect}/queries.conf
}
EOF

ln -sf ../mods-available/sql "${FR_DIR}/mods-enabled/sql"

# Enable sql module inside sites-available/default & sites-available/inner-tunnel
python3 - "${FR_DIR}/sites-available/default" "${FR_DIR}/sites-available/inner-tunnel" <<'PYEOF'
import re
import sys
from pathlib import Path

for path_str in sys.argv[1:]:
    p = Path(path_str)
    if not p.exists():
        continue
    text = p.read_text(encoding="utf-8")
    updated = re.sub(r'^([ \t]*)#?[ \t]*-sql\b', r'\1sql', text, flags=re.MULTILINE)
    p.write_text(updated, encoding="utf-8")
PYEOF

chown -R "${FR_USER}:${FR_GROUP}" "${FR_DIR}/mods-available/sql" "${FR_DIR}/mods-enabled/sql"
chmod 640 "${FR_DIR}/mods-available/sql"

log_info "Memvalidasi konfigurasi FreeRADIUS (freeradius -CX)..."
if ! freeradius -CX >/tmp/freeradius-check.log 2>&1; then
    tail -n 40 /tmp/freeradius-check.log >&2
    die "Validasi konfigurasi FreeRADIUS gagal! Periksa /tmp/freeradius-check.log"
fi
rm -f /tmp/freeradius-check.log

systemctl enable freeradius
systemctl restart freeradius

# Allow www-data to restart ONLY freeradius when NAS routers are added/updated/deleted from the panel
cat > /etc/sudoers.d/app-radius-freeradius <<'EOF'
www-data ALL=(root) NOPASSWD: /usr/bin/systemctl restart freeradius, /bin/systemctl restart freeradius
EOF
chmod 440 /etc/sudoers.d/app-radius-freeradius
visudo -cf /etc/sudoers.d/app-radius-freeradius >/dev/null

# Allow www-data to run ONLY this app's update.sh for one-click web updates
cat > /etc/sudoers.d/app-radius-updater <<EOF
www-data ALL=(root) NOPASSWD: /usr/bin/bash ${INSTALL_DIR}/update.sh, /bin/bash ${INSTALL_DIR}/update.sh
EOF
chmod 440 /etc/sudoers.d/app-radius-updater
visudo -cf /etc/sudoers.d/app-radius-updater >/dev/null

# Allow www-data to run ONLY vpn-tunnel.sh for CHR VPN Hub auto-connect
cat > /etc/sudoers.d/app-radius-vpn <<EOF
www-data ALL=(root) NOPASSWD: /usr/bin/bash ${INSTALL_DIR}/vpn-tunnel.sh *, /bin/bash ${INSTALL_DIR}/vpn-tunnel.sh *
EOF
chmod 440 /etc/sudoers.d/app-radius-vpn
visudo -cf /etc/sudoers.d/app-radius-vpn >/dev/null

# Allow php8.3-fpm mount namespace to write WireGuard/PPP VPN configs when managed from panel
# Use "-" prefix so systemd never fails with 226/NAMESPACE if a directory does not exist
mkdir -p /etc/wireguard /etc/ppp /etc/systemd/system/php8.3-fpm.service.d
chmod 700 /etc/wireguard
cat > /etc/systemd/system/php8.3-fpm.service.d/radiusops-vpn.conf <<'EOF'
[Service]
ReadWritePaths=-/etc/wireguard -/etc/ppp -/etc/systemd/system
EOF
systemctl daemon-reload >/dev/null 2>&1 || true

log_ok "FreeRADIUS 3 aktif, terhubung ke MariaDB & auto-reload NAS siap."

# ==============================================================================
# 6. Clone & Install Laravel Panel (app-radius)
# ==============================================================================
log_section "7/9 Mengunduh & Memasang Panel RadiusOps"

if [[ -d "${INSTALL_DIR}/.git" ]]; then
    log_info "Repository sudah ada di ${INSTALL_DIR}, memperbarui dari ${REPO_BRANCH}..."
    git -C "$INSTALL_DIR" fetch origin "$REPO_BRANCH"
    git -C "$INSTALL_DIR" checkout "$REPO_BRANCH"
    git -C "$INSTALL_DIR" pull --ff-only origin "$REPO_BRANCH"
else
    mkdir -p "$(dirname "$INSTALL_DIR")"
    if [[ -d "$INSTALL_DIR" && -n "$(ls -A "$INSTALL_DIR" 2>/dev/null)" ]]; then
        die "Direktori ${INSTALL_DIR} sudah ada dan tidak kosong. Gunakan direktori lain."
    fi
    git clone --branch "$REPO_BRANCH" --depth 1 "$REPO_URL" "$INSTALL_DIR"
fi

cd "$INSTALL_DIR"

SESSION_SECURE="false"
if [[ "$ENABLE_HTTPS" == "y" ]]; then
    SESSION_SECURE="true"
fi

cat > "${INSTALL_DIR}/.env" <<EOF
APP_NAME="RadiusOps"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=${APP_URL}
APP_TIMEZONE=${APP_TIMEZONE}

APP_LOCALE=id
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=id_ID

APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning

# Primary Application Database
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=${APP_DB_NAME}
DB_USERNAME=${APP_DB_USER}
DB_PASSWORD=${APP_DB_PASS}

# Secondary FreeRADIUS Database
RADIUS_DB_HOST=127.0.0.1
RADIUS_DB_PORT=3306
RADIUS_DB_DATABASE=${RAD_DB_NAME}
RADIUS_DB_USERNAME=${RAD_DB_USER}
RADIUS_DB_PASSWORD=${RAD_DB_PASS}
RADIUS_DB_TIMEOUT=2
RADIUS_AUTO_RELOAD=true

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=${SESSION_SECURE}

BROADCAST_CONNECTION=reverb
FILESYSTEM_DISK=local
QUEUE_CONNECTION=sync
CACHE_STORE=database

REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_APP_ID=${REVERB_APP_ID}
REVERB_APP_KEY=${REVERB_APP_KEY}
REVERB_APP_SECRET=${REVERB_APP_SECRET}
REVERB_HOST="127.0.0.1"
REVERB_PORT=8080
REVERB_SCHEME=http

VITE_APP_NAME="\${APP_NAME}"
VITE_REVERB_APP_KEY="\${REVERB_APP_KEY}"
VITE_REVERB_HOST=""
VITE_REVERB_PORT=${REVERB_CLIENT_PORT}
VITE_REVERB_SCHEME=${REVERB_CLIENT_SCHEME}
EOF

export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

php artisan key:generate --force
php artisan migrate --force
php artisan storage:link || true

log_info "Membangun aset frontend (Vite + Vue 3)..."
# Remove any partial node_modules & install fresh Linux native bindings (Tailwind v4 / Vite 8)
rm -rf node_modules
npm install --include=dev --no-audit --no-fund --no-package-lock
npm run build

# Create the Administrator account & seed default voucher templates
log_info "Membuat akun Administrator..."
printf '%s\n' "$ADMIN_PASS" | php artisan radius:create-admin \
    --name="$ADMIN_NAME" \
    --username="$ADMIN_USER" \
    --email="$ADMIN_EMAIL" \
    --password-stdin \
    --seed-defaults \
    --no-interaction

php artisan optimize

chown -R www-data:www-data "$INSTALL_DIR"
chmod -R 775 "${INSTALL_DIR}/storage" "${INSTALL_DIR}/bootstrap/cache"
chmod -R g+rX "${INSTALL_DIR}/public"
chmod 640 "${INSTALL_DIR}/.env"
chmod +x "${INSTALL_DIR}/install.sh" "${INSTALL_DIR}/update.sh" "${INSTALL_DIR}/vpn-tunnel.sh" 2>/dev/null || true

# ==============================================================================
# 7. Configure Caddy Web Server, Systemd Services & Scheduler
# ==============================================================================
log_section "8/9 Konfigurasi Caddy Web Server, Realtime Services & Scheduler"

# Allow caddy user to access php8.3-fpm unix socket (/run/php/php8.3-fpm.sock) & static files
if id -u caddy >/dev/null 2>&1; then
    usermod -aG www-data caddy
fi

if [[ -f /etc/caddy/Caddyfile && ! -f /etc/caddy/Caddyfile.bak.orig ]]; then
    cp -a /etc/caddy/Caddyfile /etc/caddy/Caddyfile.bak.orig
fi

cat > /etc/caddy/Caddyfile <<EOF
{
    servers {
        trusted_proxies static private_ranges
    }
}

${CADDY_SITE_ADDR} {
    root * ${INSTALL_DIR}/public
    encode zstd gzip

    header -X-Powered-By
    header -Server

    request_body {
        max_size 64MB
    }

    # Block hidden files (.env, .git, etc.) except .well-known
    @forbidden {
        path /.*
        not path /.well-known/*
    }
    respond @forbidden 404

    # Laravel Reverb WebSocket Proxy (Upgrade/Connection handled automatically by Caddy)
    @reverb path /app /app/* /apps /apps/*
    handle @reverb {
        reverse_proxy 127.0.0.1:8080
    }

    # PHP 8.3 FPM + Static File Server
    php_fastcgi unix//run/php/php8.3-fpm.sock
    file_server
}
EOF

caddy fmt --overwrite /etc/caddy/Caddyfile >/dev/null 2>&1 || true
caddy validate --config /etc/caddy/Caddyfile

systemctl enable php8.3-fpm caddy
systemctl daemon-reload >/dev/null 2>&1 || true
if ! systemctl restart php8.3-fpm; then
    log_warn "php8.3-fpm gagal restart dengan drop-in VPN; menghapus drop-in opsional dan mencoba ulang..."
    rm -f /etc/systemd/system/php8.3-fpm.service.d/radiusops-vpn.conf
    systemctl daemon-reload >/dev/null 2>&1 || true
    systemctl restart php8.3-fpm
fi
systemctl restart caddy
log_ok "Caddy & PHP 8.3-FPM aktif dan melayani ${APP_URL}."

# Systemd service: Laravel Reverb (Realtime WebSocket)
cat > /etc/systemd/system/radius-reverb.service <<EOF
[Unit]
Description=RadiusOps Laravel Reverb WebSocket Server
After=network.target mariadb.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${INSTALL_DIR}
ExecStart=/usr/bin/php8.3 ${INSTALL_DIR}/artisan reverb:start --host=127.0.0.1 --port=8080
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF

# Systemd service: FreeRADIUS Session Watcher
cat > /etc/systemd/system/radius-watcher.service <<EOF
[Unit]
Description=RadiusOps FreeRADIUS Session Watcher
After=network.target mariadb.service freeradius.service radius-reverb.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${INSTALL_DIR}
ExecStart=/usr/bin/php8.3 ${INSTALL_DIR}/artisan radius:watch-sessions --interval=2
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now radius-reverb.service radius-watcher.service

# Laravel Scheduler Cron
cat > /etc/cron.d/app-radius <<EOF
* * * * * www-data cd ${INSTALL_DIR} && /usr/bin/php8.3 artisan schedule:run >> /dev/null 2>&1
EOF
chmod 644 /etc/cron.d/app-radius

# ==============================================================================
# 8. Firewall (UFW) & Save Credentials Summary
# ==============================================================================
log_section "9/9 Finalisasi Firewall & Penyimpanan Info Instalasi"

if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    if [[ "$ENABLE_HTTPS" == "y" ]]; then
        ufw allow 80/tcp comment "RadiusOps Caddy HTTP" >/dev/null 2>&1 || true
        ufw allow 443/tcp comment "RadiusOps Caddy HTTPS" >/dev/null 2>&1 || true
        ufw allow 443/udp comment "RadiusOps Caddy HTTP/3" >/dev/null 2>&1 || true
    else
        ufw allow "${HTTP_PORT}/tcp" comment "RadiusOps Caddy HTTP" >/dev/null 2>&1 || true
    fi
    ufw allow 1812/udp comment "FreeRADIUS Auth" >/dev/null 2>&1 || true
    ufw allow 1813/udp comment "FreeRADIUS Acct" >/dev/null 2>&1 || true
    ufw allow 3799/udp comment "FreeRADIUS CoA/DM" >/dev/null 2>&1 || true
    log_ok "Rule firewall UFW (Caddy + RADIUS 1812/1813/3799 udp) ditambahkan."
fi

umask 077
cat > "$CRED_FILE" <<EOF
======================================================================
RadiusOps (app-radius) — Informasi Instalasi
Tanggal: $(date '+%Y-%m-%d %H:%M:%S %Z')
======================================================================
Panel URL       : ${APP_URL}/login
Web Server      : Caddy (/etc/caddy/Caddyfile)
Install Dir     : ${INSTALL_DIR}

[Akun Administrator]
Nama            : ${ADMIN_NAME}
Username        : ${ADMIN_USER}
Email           : ${ADMIN_EMAIL}

[Database Panel (MariaDB)]
Database        : ${APP_DB_NAME}
Username        : ${APP_DB_USER}
Password        : ${APP_DB_PASS}

[Database FreeRADIUS (MariaDB)]
Database        : ${RAD_DB_NAME}
Username        : ${RAD_DB_USER}
Password        : ${RAD_DB_PASS}

[Port FreeRADIUS]
Auth            : 1812/udp
Accounting      : 1813/udp
CoA / Disconnect: 3799/udp
======================================================================
EOF
chmod 600 "$CRED_FILE"

echo ""
echo -e "${BOLD}${GREEN}======================================================================${NC}"
echo -e "${BOLD}${GREEN}   INSTALASI RADIUSOPS (CADDY) & FREERADIUS BERHASIL SELESAI!         ${NC}"
echo -e "${BOLD}${GREEN}======================================================================${NC}"
echo ""
echo -e "  ${BOLD}Panel Login URL${NC} : ${CYAN}${APP_URL}/login${NC}"
echo -e "  ${BOLD}Username${NC}        : ${GREEN}${ADMIN_USER}${NC}"
echo -e "  ${BOLD}Email${NC}           : ${GREEN}${ADMIN_EMAIL}${NC}"
echo -e "  ${BOLD}Password${NC}        : (sesuai yang Anda masukkan tadi)"
echo ""
echo -e "  ${BOLD}Web Server${NC}      : Caddy (/etc/caddy/Caddyfile)"
echo -e "  ${BOLD}FreeRADIUS Ports${NC}: 1812/udp (Auth), 1813/udp (Acct), 3799/udp (CoA)"
echo -e "  ${BOLD}File Kredensial${NC} : ${YELLOW}${CRED_FILE}${NC} (chmod 600)"
echo ""
echo -e "  ${BOLD}Cek Status Service:${NC}"
echo "    systemctl status freeradius caddy php8.3-fpm mariadb radius-reverb radius-watcher"
echo ""
echo -e "  ${BOLD}Tambah Akun Admin Lain (kapan saja):${NC}"
echo "    cd ${INSTALL_DIR} && sudo -u www-data php artisan radius:create-admin"
echo ""
echo -e "${GREEN}Silakan buka ${APP_URL}/login di browser Anda untuk langsung masuk!${NC}"
echo ""
