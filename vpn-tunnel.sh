#!/usr/bin/env bash
# ==============================================================================
# RadiusOps (app-radius) — Safe VM VPN Tunnel Helper (Ubuntu Server & Debian)
# Connects this local RadiusOps VM to a MikroTik CHR VPN Hub via WireGuard,
# SSTP, or L2TP so branch MikroTik routers on any network can reach FreeRADIUS.
# ==============================================================================

set -euo pipefail

export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:${PATH}"
export DEBIAN_FRONTEND=noninteractive

ACTION="${1:-}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VPN_STATE_DIR="${APP_DIR}/storage/app/vpn"
WG_IFACE_DEFAULT="wg-radiusops"

json_escape() {
    python3 -c 'import json,sys; print(json.dumps(sys.argv[1]))' "$1"
}

stop_all_tunnels() {
    local wg_iface="${1:-$WG_IFACE_DEFAULT}"
    systemctl disable --now "wg-quick@${wg_iface}" >/dev/null 2>&1 || true
    wg-quick down "${VPN_STATE_DIR}/${wg_iface}.conf" >/dev/null 2>&1 || true
    wg-quick down "$wg_iface" >/dev/null 2>&1 || true
    ip link del dev "$wg_iface" >/dev/null 2>&1 || true
    systemctl disable --now radiusops-vpn-sstp.service >/dev/null 2>&1 || true
    if [[ -p /var/run/xl2tpd/l2tp-control ]]; then
        echo "d radiusops-vpn" > /var/run/xl2tpd/l2tp-control 2>/dev/null || true
    fi
}

cmd_status() {
    local iface="${2:-$WG_IFACE_DEFAULT}"
    local hub_ip="${3:-}"
    local proto="${4:-wireguard}"

    local connected="false"
    local local_ip=""
    local ping_ms=""
    local handshake=""
    local rx_bytes="0"
    local tx_bytes="0"

    if [[ "$proto" == "wireguard" ]]; then
        local ip_out
        ip_out="$(ip -4 -o addr show dev "$iface" 2>/dev/null | awk '{print $4}' | head -n1 || true)"
        if [[ -n "$ip_out" ]]; then
            connected="true"
            local_ip="${ip_out%%/*}"
        fi
        if command -v wg >/dev/null 2>&1 && wg show "$iface" dump >/dev/null 2>&1; then
            local peer_line
            peer_line="$(wg show "$iface" dump 2>/dev/null | tail -n +2 | head -n1 || true)"
            if [[ -n "$peer_line" ]]; then
                handshake="$(echo "$peer_line" | awk '{print $5}')"
                rx_bytes="$(echo "$peer_line" | awk '{print $6}')"
                tx_bytes="$(echo "$peer_line" | awk '{print $7}')"
            fi
        fi
    else
        # SSTP or L2TP creates ppp0/ppp* interface
        local ppp_line
        ppp_line="$(ip -4 -o addr show 2>/dev/null | grep -E ' ppp[0-9]+' | head -n1 || true)"
        if [[ -n "$ppp_line" ]]; then
            connected="true"
            local_ip="$(echo "$ppp_line" | awk '{print $4}' | cut -d/ -f1)"
        fi
    fi

    if [[ -n "$hub_ip" ]]; then
        local ping_out
        ping_out="$(ping -c 1 -W 2 "$hub_ip" 2>/dev/null | grep -oE 'time=[0-9.]+' | head -n1 | cut -d= -f2 || true)"
        if [[ -n "$ping_out" ]]; then
            ping_ms="$ping_out"
            connected="true"
        fi
    fi

    python3 - "$connected" "$local_ip" "$ping_ms" "$handshake" "$rx_bytes" "$tx_bytes" <<'PYEOF'
import json, sys
connected, local_ip, ping_ms, handshake, rx, tx = sys.argv[1:7]
print(json.dumps({
    "connected": connected == "true",
    "local_ip": local_ip or None,
    "ping_ms": float(ping_ms) if ping_ms else None,
    "last_handshake": int(handshake) if handshake.isdigit() and int(handshake) > 0 else None,
    "rx_bytes": int(rx) if rx.isdigit() else 0,
    "tx_bytes": int(tx) if tx.isdigit() else 0,
}))
PYEOF
}

cmd_apply() {
    local cfg_file="${2:-}"
    if [[ -z "$cfg_file" || ! -f "$cfg_file" ]]; then
        echo '{"ok":false,"message":"File konfigurasi VPN tidak ditemukan."}'
        exit 1
    fi

    # Parse & strictly validate JSON safely via python3 (defense-in-depth against config/systemd injection)
    eval "$(python3 - "$cfg_file" <<'PYEOF'
import json, re, shlex, sys
data = json.loads(open(sys.argv[1], encoding="utf-8").read())

def clean(k):
    v = "" if data.get(k) is None else str(data.get(k))
    if "\n" in v or "\r" in v or "\x00" in v:
        raise SystemExit(f"Invalid control character in {k}")
    return v.strip()

vals = {k: clean(k) for k in [
    "vm_protocol", "public_host", "subnet", "hub_vpn_ip", "server_vpn_ip",
    "cidr_prefix", "wg_interface", "wg_port", "chr_wg_public_key",
    "server_wg_private_key", "server_ppp_username", "server_ppp_password",
    "l2tp_ipsec_secret"
]}

if vals["vm_protocol"] not in ("wireguard", "sstp", "l2tp"):
    raise SystemExit("Invalid vm_protocol")
if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.:-]{0,254}", vals["public_host"]):
    raise SystemExit("Invalid public_host")
if not re.fullmatch(r"[0-9.]+/[0-9]{1,2}", vals["subnet"]):
    raise SystemExit("Invalid subnet")
for ipk in ("hub_vpn_ip", "server_vpn_ip"):
    if not re.fullmatch(r"[0-9.]+", vals[ipk]):
        raise SystemExit(f"Invalid {ipk}")
if vals["wg_port"] and not vals["wg_port"].isdigit():
    raise SystemExit("Invalid wg_port")
if vals["server_ppp_username"] and not re.fullmatch(r"[A-Za-z0-9._-]{1,120}", vals["server_ppp_username"]):
    raise SystemExit("Invalid server_ppp_username")

for k, val in vals.items():
    print(f"VPN_{k.upper()}={shlex.quote(val)}")
PYEOF
    )"

    # Delete temp secret file immediately after reading
    rm -f "$cfg_file"

    local iface="${VPN_WG_INTERFACE:-$WG_IFACE_DEFAULT}"
    # Sanitize interface name (alphanumeric, dash, underscore, max 15 chars)
    iface="$(echo "$iface" | tr -cd 'A-Za-z0-9_-' | head -c 15)"
    iface="${iface:-$WG_IFACE_DEFAULT}"

    stop_all_tunnels "$iface"

    if [[ "$VPN_VM_PROTOCOL" == "wireguard" ]]; then
        if ! command -v wg >/dev/null 2>&1 || ! command -v wg-quick >/dev/null 2>&1; then
            local apt_err
            if ! apt_err="$(apt-get update -qq 2>&1 && apt-get install -y -qq --no-install-recommends wireguard-tools iproute2 2>&1)"; then
                python3 - "$apt_err" <<'PYEOF'
import json, sys
print(json.dumps({"ok": False, "message": "Gagal install wireguard-tools: " + sys.argv[1][-300:]}))
PYEOF
                exit 1
            fi
        fi

        # Verify kernel WireGuard support (especially relevant inside Proxmox LXC containers)
        local test_if="wgtest$$"
        local probe_err=""
        if ! probe_err="$(ip link add dev "$test_if" type wireguard 2>&1)"; then
            if echo "$probe_err" | grep -qiE "Operation not supported|not permitted|Cannot find device"; then
                python3 - "$probe_err" <<'PYEOF'
import json, sys
msg = (
    "Kernel WireGuard belum aktif di container LXC (" + sys.argv[1].strip() + "). "
    "Di Proxmox Host (bukan di dalam CT), jalankan: modprobe wireguard && echo wireguard >> /etc/modules-load.d/wireguard.conf "
    "(atau jika pakai SSTP/L2TP tambahkan /dev/ppp & /dev/net/tun di /etc/pve/lxc/<CTID>.conf)."
)
print(json.dumps({"ok": False, "message": msg}))
PYEOF
                exit 1
            fi
        else
            ip link del dev "$test_if" 2>/dev/null || true
        fi

        # Store config inside writable app storage first (works even when php-fpm ProtectSystem=full mounts /etc read-only)
        mkdir -p "${VPN_STATE_DIR}"
        chmod 700 "${VPN_STATE_DIR}"
        local local_conf="${VPN_STATE_DIR}/${iface}.conf"

        cat > "${local_conf}" <<EOF
[Interface]
PrivateKey = ${VPN_SERVER_WG_PRIVATE_KEY}
Address = ${VPN_SERVER_VPN_IP}/${VPN_CIDR_PREFIX:-24}

[Peer]
PublicKey = ${VPN_CHR_WG_PUBLIC_KEY}
Endpoint = ${VPN_PUBLIC_HOST}:${VPN_WG_PORT:-51820}
AllowedIPs = ${VPN_SUBNET}
PersistentKeepalive = 25
EOF
        chmod 600 "${local_conf}"

        # Best-effort copy to /etc/wireguard for reboot persistence when /etc is writable
        if mkdir -p /etc/wireguard 2>/dev/null && cp -f "${local_conf}" "/etc/wireguard/${iface}.conf" 2>/dev/null; then
            chmod 700 /etc/wireguard 2>/dev/null || true
            chmod 600 "/etc/wireguard/${iface}.conf" 2>/dev/null || true
            systemctl enable "wg-quick@${iface}" >/dev/null 2>&1 || true
        fi

        local start_err=""
        if ! start_err="$(wg-quick up "${local_conf}" 2>&1)"; then
            python3 - "$start_err" <<'PYEOF'
import json, sys
print(json.dumps({"ok": False, "message": "wg-quick gagal dijalankan: " + sys.argv[1].strip()[-400:]}))
PYEOF
            exit 1
        fi
        sleep 2

        local st
        st="$(cmd_status status "$iface" "$VPN_HUB_VPN_IP" "wireguard")"
        python3 - "$st" <<'PYEOF'
import json, sys
st = json.loads(sys.argv[1])
st["ok"] = True
st["message"] = "WireGuard tunnel aktif di VM" + (f" (Ping CHR: {st['ping_ms']} ms)" if st.get("ping_ms") else " (menunggu handshake CHR)")
print(json.dumps(st))
PYEOF
        return 0
    fi

    if [[ "$VPN_VM_PROTOCOL" == "sstp" ]]; then
        if [[ ! -c /dev/ppp ]]; then
            echo '{"ok":false,"message":"Device /dev/ppp tidak tersedia di LXC Proxmox. Tambahkan di /etc/pve/lxc/<CTID>.conf pada Host Proxmox: lxc.cgroup2.devices.allow: c 108:0 rwm dan lxc.mount.entry: /dev/ppp dev/ppp none bind,create=file 0 0 lalu reboot CT (atau gunakan WireGuard yang tidak butuh /dev/ppp)."}'
            exit 1
        fi

        if ! command -v sstpc >/dev/null 2>&1; then
            local apt_err
            if ! apt_err="$(apt-get update -qq 2>&1 && apt-get install -y -qq --no-install-recommends sstp-client ppp 2>&1)"; then
                python3 - "$apt_err" <<'PYEOF'
import json, sys
print(json.dumps({"ok": False, "message": "Gagal install sstp-client: " + sys.argv[1][-300:]}))
PYEOF
                exit 1
            fi
        fi

        mkdir -p /etc/ppp/ip-up.d
        cat > /etc/ppp/ip-up.d/99-radiusops-vpn <<EOF
#!/bin/sh
ip route replace ${VPN_SUBNET} dev "\$1" 2>/dev/null || true
EOF
        chmod 755 /etc/ppp/ip-up.d/99-radiusops-vpn

        cat > /etc/systemd/system/radiusops-vpn-sstp.service <<EOF
[Unit]
Description=RadiusOps SSTP VPN Tunnel to MikroTik CHR Hub
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/sbin/sstpc --cert-warn --user ${VPN_SERVER_PPP_USERNAME} --password ${VPN_SERVER_PPP_PASSWORD} ${VPN_PUBLIC_HOST} noauth refuse-eap require-mschap-v2 persist holdoff 5 maxfail 0
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF
        chmod 600 /etc/systemd/system/radiusops-vpn-sstp.service
        systemctl daemon-reload
        local sstp_err=""
        if ! sstp_err="$(systemctl enable --now radiusops-vpn-sstp.service 2>&1)"; then
            python3 - "$sstp_err" <<'PYEOF'
import json, sys
print(json.dumps({"ok": False, "message": "Gagal menjalankan service SSTP: " + sys.argv[1][-300:]}))
PYEOF
            exit 1
        fi
        sleep 3

        local st
        st="$(cmd_status status "$iface" "$VPN_HUB_VPN_IP" "sstp")"
        python3 - "$st" <<'PYEOF'
import json, sys
st = json.loads(sys.argv[1])
st["ok"] = True
st["message"] = "SSTP tunnel dijalankan di VM" + (f" (Ping CHR: {st['ping_ms']} ms)" if st.get("ping_ms") else " (menunggu koneksi PPP ke CHR)")
print(json.dumps(st))
PYEOF
        return 0
    fi

    echo '{"ok":false,"message":"Untuk protokol L2TP di VM, disarankan gunakan WireGuard (CHR ROS v7) atau SSTP (CHR ROS v6/v7) sebagai link VM-ke-CHR, sementara router cabang tetap bebas memakai L2TP/SSTP/WireGuard."}'
    exit 1
}

case "$ACTION" in
    apply)
        cmd_apply "$@"
        ;;
    disconnect)
        stop_all_tunnels "${2:-$WG_IFACE_DEFAULT}"
        echo '{"ok":true,"message":"Tunnel VPN di VM berhasil diputus."}'
        ;;
    status)
        cmd_status "$@"
        ;;
    *)
        echo '{"ok":false,"message":"Aksi tidak dikenal. Gunakan: apply | disconnect | status"}'
        exit 1
        ;;
esac
