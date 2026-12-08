#!/usr/bin/env bash
# ==============================================================================
# RadiusOps (app-radius) — Safe One-Command Updater (Ubuntu Server & Debian)
# Usage: sudo bash /var/www/app-radius/update.sh
# ==============================================================================

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_BRANCH="${REPO_BRANCH:-main}"
STATUS_FILE="${APP_DIR}/storage/app/update-status.json"
LOG_FILE="${APP_DIR}/storage/logs/app-update.log"
STARTED_AT="$(date -Iseconds)"

mkdir -p "$(dirname "$STATUS_FILE")" "$(dirname "$LOG_FILE")"
: > "$LOG_FILE"

write_status() {
    local status="$1"
    local step="$2"
    local err="${3:-}"
    local old_rev="${OLD_COMMIT:-}"
    local new_rev="${NEW_COMMIT:-}"
    local finished=""
    if [[ "$status" != "running" ]]; then
        finished="$(date -Iseconds)"
    fi

    python3 - "$STATUS_FILE" "$status" "$step" "$STARTED_AT" "$finished" "$old_rev" "$new_rev" "$err" <<'PYEOF'
import json, sys
from pathlib import Path

path, status, step, started_at, finished_at, old_rev, new_rev, err = sys.argv[1:9]
data = {
    "status": status,
    "step": step,
    "started_at": started_at,
    "finished_at": finished_at or None,
    "old_commit": old_rev or None,
    "new_commit": new_rev or None,
    "error": err or None,
}
Path(path).write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding="utf-8")
PYEOF
    chown www-data:www-data "$STATUS_FILE" "$LOG_FILE" 2>/dev/null || true
}

log() {
    echo "[$(date '+%H:%M:%S')] $*" | tee -a "$LOG_FILE"
}

on_error() {
    local code=$?
    log "ERROR: Update gagal pada langkah '${CURRENT_STEP:-unknown}' (exit code: ${code})."
    write_status "failed" "${CURRENT_STEP:-Gagal}" "Proses update gagal pada langkah: ${CURRENT_STEP:-unknown} (exit code ${code})"
    exit "$code"
}
trap on_error ERR

cd "$APP_DIR"
export COMPOSER_ALLOW_SUPERUSER=1
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:${PATH}"

# Allow root to run git in www-data owned repo
git config --global --add safe.directory "$APP_DIR" 2>/dev/null || true

OLD_COMMIT="$(git rev-parse --short HEAD 2>/dev/null || echo 'unknown')"
NEW_COMMIT="$OLD_COMMIT"

CURRENT_STEP="Mengunduh pembaruan dari GitHub"
write_status "running" "$CURRENT_STEP"
log "==> ${CURRENT_STEP} (branch: ${REPO_BRANCH})..."
git fetch origin "$REPO_BRANCH" >> "$LOG_FILE" 2>&1
# Discard local package-lock drift if any before fast-forward pull
git checkout -- package-lock.json >> "$LOG_FILE" 2>&1 || true
git pull --ff-only origin "$REPO_BRANCH" >> "$LOG_FILE" 2>&1
NEW_COMMIT="$(git rev-parse --short HEAD 2>/dev/null || echo 'unknown')"
log "Commit: ${OLD_COMMIT} -> ${NEW_COMMIT}"

CHANGED_FILES=""
if [[ "$OLD_COMMIT" != "$NEW_COMMIT" && "$OLD_COMMIT" != "unknown" ]]; then
    CHANGED_FILES="$(git diff --name-only "$OLD_COMMIT" "$NEW_COMMIT" 2>/dev/null || true)"
fi

if [[ ! -d vendor ]] || echo "$CHANGED_FILES" | grep -qE '^composer\.(json|lock)$'; then
    CURRENT_STEP="Memperbarui paket PHP (Composer)"
    write_status "running" "$CURRENT_STEP"
    log "==> ${CURRENT_STEP}..."
    composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist >> "$LOG_FILE" 2>&1
else
    log "==> composer.lock tidak berubah, skip composer install."
fi

if [[ ! -x node_modules/.bin/vite ]] || echo "$CHANGED_FILES" | grep -qE '^package\.json$'; then
    CURRENT_STEP="Memasang paket frontend (Node/npm)"
    write_status "running" "$CURRENT_STEP"
    log "==> ${CURRENT_STEP}..."
    rm -rf node_modules
    npm install --include=dev --no-audit --no-fund --no-package-lock >> "$LOG_FILE" 2>&1
fi

if [[ ! -f public/build/manifest.json ]] || [[ "$OLD_COMMIT" == "$NEW_COMMIT" ]] || echo "$CHANGED_FILES" | grep -qE '^(resources/|package\.json|vite\.config\.js)'; then
    CURRENT_STEP="Membangun aset frontend (Vite build)"
    write_status "running" "$CURRENT_STEP"
    log "==> ${CURRENT_STEP}..."
    npm run build >> "$LOG_FILE" 2>&1
else
    log "==> Aset frontend tidak berubah, skip Vite build."
fi

CURRENT_STEP="Menjalankan migrasi database & cache Laravel"
write_status "running" "$CURRENT_STEP"
log "==> ${CURRENT_STEP}..."
php artisan migrate --force >> "$LOG_FILE" 2>&1
php artisan optimize:clear >> "$LOG_FILE" 2>&1
php artisan optimize >> "$LOG_FILE" 2>&1

CURRENT_STEP="Menyesuaikan izin file & restart layanan"
write_status "running" "$CURRENT_STEP"
log "==> ${CURRENT_STEP}..."
chown -R www-data:www-data "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache" "${APP_DIR}/public/build" 2>/dev/null || true
chmod -R 775 "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache" 2>/dev/null || true
chmod +x "${APP_DIR}/update.sh" "${APP_DIR}/install.sh" "${APP_DIR}/vpn-tunnel.sh" 2>/dev/null || true

# Optional /etc provisioning (only runs when /etc is writable; skipped safely under php-fpm ProtectSystem=full)
if touch /etc/.radiusops-rw-test 2>/dev/null; then
    rm -f /etc/.radiusops-rw-test 2>/dev/null || true

    if [[ -f "${APP_DIR}/vpn-tunnel.sh" && ! -f /etc/sudoers.d/app-radius-vpn ]]; then
        (
            cat > /etc/sudoers.d/app-radius-vpn <<EOF
www-data ALL=(root) NOPASSWD: /usr/bin/bash ${APP_DIR}/vpn-tunnel.sh *, /bin/bash ${APP_DIR}/vpn-tunnel.sh *
EOF
            chmod 440 /etc/sudoers.d/app-radius-vpn
            visudo -cf /etc/sudoers.d/app-radius-vpn >/dev/null 2>&1 || rm -f /etc/sudoers.d/app-radius-vpn
        ) 2>/dev/null || true
    fi

    if [[ ! -f /etc/systemd/system/php8.3-fpm.service.d/radiusops-vpn.conf ]] || ! grep -q -- '-/etc/wireguard' /etc/systemd/system/php8.3-fpm.service.d/radiusops-vpn.conf 2>/dev/null; then
        (
            mkdir -p /etc/wireguard /etc/ppp /etc/systemd/system/php8.3-fpm.service.d
            chmod 700 /etc/wireguard 2>/dev/null || true
            cat > /etc/systemd/system/php8.3-fpm.service.d/radiusops-vpn.conf <<'EOF'
[Service]
ReadWritePaths=-/etc/wireguard -/etc/ppp -/etc/systemd/system
EOF
            systemctl daemon-reload >/dev/null 2>&1 || true
        ) 2>/dev/null || true
    fi
fi

# Mark success BEFORE restarting php8.3-fpm so polling browser receives clean completion
log "==> Update selesai! (${OLD_COMMIT} -> ${NEW_COMMIT})"
write_status "success" "Update selesai (${OLD_COMMIT} -> ${NEW_COMMIT})"

# Gracefully restart services
for svc in radius-reverb radius-watcher php8.3-fpm caddy; do
    if systemctl is-active --quiet "$svc" 2>/dev/null || [[ "$svc" == "php8.3-fpm" || "$svc" == "caddy" ]]; then
        systemctl restart "$svc" >> "$LOG_FILE" 2>&1 || true
    fi
done
