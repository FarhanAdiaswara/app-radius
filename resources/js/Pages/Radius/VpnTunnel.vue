<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Activity,
    Check,
    CheckCircle2,
    ChevronDown,
    Code2,
    Copy,
    Eye,
    EyeOff,
    Globe,
    KeyRound,
    Link2,
    Loader2,
    Monitor,
    Network,
    Plus,
    Power,
    RefreshCw,
    Router as RouterIcon,
    Save,
    Server,
    Settings2,
    Share2,
    Shield,
    Terminal,
    Trash2,
    Unlink,
    Wifi,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useToast } from '../../Composables/useToast';

const props = defineProps({
    hub: { type: Object, default: null },
    peers: { type: Array, default: () => [] },
    remotePeers: { type: Array, default: () => [] },
    portForwards: { type: Array, default: () => [] },
    nextVpnIp: { type: String, default: '10.99.0.10' },
    nextNatApiPort: { type: Number, default: 18701 },
    nextPorts: {
        type: Object,
        default: () => ({ winbox: 18291, webfig: 18080, api: 18701, ssh: 18022, custom: 18500 }),
    },
    vmStatus: { type: Object, default: () => ({ connected: false }) },
    canManageVmVpn: { type: Boolean, default: false },
    isLinux: { type: Boolean, default: false },
    vpnSudoersCommand: { type: String, default: '' },
});

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const liveVmStatus = ref({ ...props.vmStatus });
const connectingVm = ref(false);
const checkingStatus = ref(false);
const syncingHub = ref(false);
const showHubApiPass = ref(false);
const showIpsecPass = ref(false);
const activeTab = ref('radius'); // 'radius' | 'remote' | 'ports'
const showHubForm = ref(!props.hub);
const showAdvancedHub = ref(false);
const showPeerModal = ref(false);
const showRemoteModal = ref(false);
const showPortModal = ref(false);
const showScriptModal = ref(false);
const scriptData = ref(null);
const loadingScript = ref(false);
const copiedKey = ref('');

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const vmProtocolOptions = [
    { value: 'wireguard', label: 'WireGuard (Rekomendasi — CHR RouterOS v7)' },
    { value: 'sstp', label: 'SSTP (Kompatibel CHR RouterOS v6 & v7)' },
    { value: 'l2tp', label: 'L2TP (CHR RouterOS v6 & v7)' },
];

const peerProtocolOptions = [
    { value: 'wireguard', label: 'WireGuard (Khusus Cabang RouterOS v7)' },
    { value: 'l2tp', label: 'L2TP Client (RouterOS v6 & v7)' },
    { value: 'sstp', label: 'SSTP Client (RouterOS v6 & v7)' },
];

const serviceTypeOptions = [
    { value: 'both', label: 'Hotspot & PPPoE' },
    { value: 'hotspot', label: 'Hotspot Saja' },
    { value: 'pppoe', label: 'PPPoE Saja' },
];

const hubForm = useForm({
    name: props.hub?.name || 'CHR VPN Hub',
    public_host: props.hub?.public_host || '',
    api_port: props.hub?.api_port || 8728,
    api_username: props.hub?.api_username || 'admin',
    api_password: '',
    api_use_ssl: props.hub?.api_use_ssl || false,
    vm_protocol: props.hub?.vm_protocol || 'wireguard',
    subnet: props.hub?.subnet || '10.99.0.0/24',
    hub_vpn_ip: props.hub?.hub_vpn_ip || '10.99.0.1',
    server_vpn_ip: props.hub?.server_vpn_ip || '10.99.0.2',
    wg_interface: props.hub?.wg_interface || 'wg-radiusops',
    wg_port: props.hub?.wg_port || 51820,
    ppp_profile: props.hub?.ppp_profile || 'vpn-radiusops',
    l2tp_ipsec_secret: '',
    server_ppp_username: props.hub?.server_ppp_username || 'radiusops-server',
    sync_chr: true,
});

const peerForm = useForm({
    name: '',
    protocol: 'wireguard',
    vpn_ip: props.nextVpnIp,
    radius_secret: '',
    service_type: 'both',
    coa_port: 3799,
    api_port: 8728,
    api_username: 'admin',
    api_password: '',
    nat_api_enabled: true,
    nat_api_port: props.nextNatApiPort,
    notes: '',
    sync_chr: true,
    register_nas: true,
});

const inputClass =
    'w-full h-10 px-3.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427] text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#562FD6]/30 focus:border-[#562FD6]/50 transition-colors';

const copyText = async (text, key) => {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-9999px';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            const ok = document.execCommand('copy');
            document.body.removeChild(ta);
            if (!ok) throw new Error('copy failed');
        }
        copiedKey.value = key;
        toast.success('Berhasil disalin ke clipboard.');
        setTimeout(() => {
            if (copiedKey.value === key) copiedKey.value = '';
        }, 1800);
    } catch {
        toast.error('Gagal menyalin teks.');
    }
};

const saveHub = () => {
    hubForm.post('/radius/vpn/hub', {
        preserveScroll: true,
        onSuccess: () => {
            hubForm.api_password = '';
            hubForm.l2tp_ipsec_secret = '';
            showHubForm.value = false;
        },
    });
};

const syncHubToChr = () => {
    syncingHub.value = true;
    router.post(
        '/radius/vpn/hub/sync',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                syncingHub.value = false;
            },
        }
    );
};

const connectVm = async () => {
    connectingVm.value = true;
    try {
        const res = await fetch('/radius/vpn/vm/connect', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            toast.warning(data.message || 'Gagal menghubungkan tunnel VPN di VM.');
            return;
        }
        liveVmStatus.value = {
            ...liveVmStatus.value,
            connected: Boolean(data.connected),
            local_ip: data.local_ip || liveVmStatus.value.local_ip,
            ping_ms: data.ping_ms ?? liveVmStatus.value.ping_ms,
        };
        toast.success(data.message || 'Tunnel VPN VM aktif!');
    } catch {
        toast.error('Gagal menghubungi endpoint VPN VM.');
    } finally {
        connectingVm.value = false;
    }
};

const disconnectVm = async () => {
    const ok = await confirmDialog({
        title: 'Putus Tunnel VPN di VM?',
        message: 'Koneksi VPN dari server RadiusOps ke CHR Hub akan diputus sementara. Router cabang tidak dapat mencapai FreeRADIUS sampai tunnel dihubungkan kembali.',
        confirmText: 'Ya, Putus VPN',
        variant: 'danger',
    });
    if (!ok) return;

    connectingVm.value = true;
    try {
        const res = await fetch('/radius/vpn/vm/disconnect', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        liveVmStatus.value = { connected: false, local_ip: null, ping_ms: null };
        toast.info(data.message || 'Tunnel VPN diputus.');
    } catch {
        toast.error('Gagal memutus tunnel VPN.');
    } finally {
        connectingVm.value = false;
    }
};

const refreshVmStatus = async () => {
    checkingStatus.value = true;
    try {
        const res = await fetch('/radius/vpn/vm/status', {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (data?.status) {
            liveVmStatus.value = data.status;
        }
    } finally {
        checkingStatus.value = false;
    }
};

const openPeerModal = () => {
    peerForm.reset();
    peerForm.vpn_ip = props.nextVpnIp;
    peerForm.protocol = props.hub?.vm_protocol === 'wireguard' ? 'wireguard' : 'l2tp';
    peerForm.service_type = 'both';
    peerForm.coa_port = 3799;
    peerForm.api_port = 8728;
    peerForm.api_username = 'admin';
    peerForm.nat_api_enabled = true;
    peerForm.nat_api_port = props.nextNatApiPort;
    peerForm.sync_chr = true;
    peerForm.register_nas = true;
    showPeerModal.value = true;
};

const submitPeer = () => {
    peerForm.post('/radius/vpn/peers', {
        preserveScroll: true,
        onSuccess: () => {
            showPeerModal.value = false;
        },
    });
};

const openScriptModal = async (peer) => {
    loadingScript.value = true;
    scriptData.value = null;
    showScriptModal.value = true;
    try {
        const res = await fetch(`/radius/vpn/peers/${peer.id}/script`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.message || 'Gagal mengambil script.');
        }
        scriptData.value = data;
    } catch (err) {
        toast.error(err.message || 'Gagal memuat script MikroTik.');
        showScriptModal.value = false;
    } finally {
        loadingScript.value = false;
    }
};

const syncPeer = (peer) => {
    router.post(`/radius/vpn/peers/${peer.id}/sync`, {}, { preserveScroll: true });
};

const deletePeer = async (peer) => {
    if (peer.in_nas) {
        toast.warning(
            `Tunnel "${peer.name}" (${peer.vpn_ip}) tidak dapat dihapus karena masih terdaftar di menu Router & NAS. Hapus dulu di Router & NAS.`,
            { title: 'Masih Terdaftar di NAS' }
        );
        return;
    }

    const ok = await confirmDialog({
        title: 'Hapus Tunnel VPN Cabang?',
        message: 'Konfigurasi VPN client & route di MikroTik cabang serta peer + rule DST-NAT di MikroTik CHR akan dihapus otomatis.',
        detail: `${peer.name} (${peer.vpn_ip} • ${peer.protocol.toUpperCase()})`,
        confirmText: 'Ya, Hapus Tunnel',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/vpn/peers/${peer.id}`, { preserveScroll: true });
};

const remoteForm = useForm({
    name: '',
    protocol: 'l2tp',
    vpn_ip: props.nextVpnIp,
    ppp_username: '',
    ppp_password: '',
    notes: '',
    sync_chr: true,
    preset_winbox: true,
    preset_webfig: false,
    preset_api: false,
    preset_ssh: false,
    custom_label: '',
    custom_target_port: '',
    custom_public_port: '',
});

const pfPresets = [
    { value: 'winbox', label: 'Winbox', targetPort: 8291, protocol: 'tcp' },
    { value: 'webfig', label: 'WebFig', targetPort: 80, protocol: 'tcp' },
    { value: 'api', label: 'RouterOS API', targetPort: 8728, protocol: 'tcp' },
    { value: 'ssh', label: 'SSH', targetPort: 22, protocol: 'tcp' },
    { value: 'custom', label: 'Custom Port', targetPort: 8080, protocol: 'tcp' },
];

const pfProtocolOptions = [
    { value: 'tcp', label: 'TCP' },
    { value: 'udp', label: 'UDP' },
];

const portForm = useForm({
    vpn_peer_id: '',
    service_preset: 'winbox',
    label: 'Winbox',
    protocol: 'tcp',
    public_port: props.nextPorts?.winbox || 18291,
    target_ip: '',
    target_port: 8291,
    notes: '',
    sync_chr: true,
});

const allPeerOptions = computed(() => [
    ...props.peers.map((p) => ({ value: p.id, label: `[RADIUS] ${p.name} (${p.vpn_ip})`, vpn_ip: p.vpn_ip })),
    ...props.remotePeers.map((p) => ({ value: p.id, label: `[Remote] ${p.name} (${p.vpn_ip})`, vpn_ip: p.vpn_ip })),
]);

const openRemoteModal = () => {
    remoteForm.reset();
    remoteForm.vpn_ip = props.nextVpnIp;
    remoteForm.protocol = props.hub?.vm_protocol === 'wireguard' ? 'wireguard' : 'l2tp';
    remoteForm.sync_chr = true;
    remoteForm.preset_winbox = true;
    showRemoteModal.value = true;
};

const submitRemotePeer = () => {
    remoteForm.post('/radius/vpn/remote-peers', {
        preserveScroll: true,
        onSuccess: () => {
            showRemoteModal.value = false;
            activeTab.value = 'remote';
        },
    });
};

const selectPfPreset = (presetVal) => {
    const found = pfPresets.find((x) => x.value === presetVal) || pfPresets[0];
    portForm.service_preset = found.value;
    portForm.label = found.value === 'custom' ? '' : found.label;
    portForm.target_port = found.targetPort;
    portForm.protocol = found.protocol;
    portForm.public_port = props.nextPorts?.[found.value] || 18500;
};

const openPortModal = (preselectPeer = null) => {
    portForm.reset();
    selectPfPreset('winbox');
    const target = preselectPeer || props.peers[0] || props.remotePeers[0] || null;
    if (target) {
        portForm.vpn_peer_id = target.id;
        portForm.target_ip = target.vpn_ip;
    }
    portForm.sync_chr = true;
    showPortModal.value = true;
};

const onPortPeerChange = (peerId) => {
    const found = allPeerOptions.value.find((o) => Number(o.value) === Number(peerId));
    if (found) {
        portForm.target_ip = found.vpn_ip;
    }
};

const submitPortForward = () => {
    portForm.post('/radius/vpn/port-forwards', {
        preserveScroll: true,
        onSuccess: () => {
            showPortModal.value = false;
        },
    });
};

const togglePeer = (peer) => {
    router.post(`/radius/vpn/peers/${peer.id}/toggle`, {}, { preserveScroll: true });
};

const togglePortForward = (pf) => {
    router.post(`/radius/vpn/port-forwards/${pf.id}/toggle`, {}, { preserveScroll: true });
};

const deletePortForward = async (pf) => {
    const ok = await confirmDialog({
        title: 'Hapus Rule DST-NAT?',
        message: 'Rule port forwarding DST-NAT ini akan dihapus dari MikroTik CHR dan panel.',
        detail: `${pf.label} • ${props.hub?.public_host || 'CHR'}:${pf.public_port} → ${pf.target_ip}:${pf.target_port}`,
        confirmText: 'Ya, Hapus Rule',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/vpn/port-forwards/${pf.id}`, { preserveScroll: true });
};

const protocolBadge = (proto) => {
    if (proto === 'wireguard') return 'bg-cyan-500/12 text-cyan-700 dark:text-cyan-300';
    if (proto === 'sstp') return 'bg-violet-500/12 text-violet-700 dark:text-violet-300';
    return 'bg-amber-500/12 text-amber-700 dark:text-amber-300';
};
</script>

<template>
    <Head title="VPN Hub CHR" />

    <AppLayout title="VPN Hub CHR">
        <div class="space-y-6">
            <!-- Top Architecture & Live Status Banner -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-5 shadow-xs space-y-4">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                    <div class="flex items-start gap-3.5">
                        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#14C3D6] text-white flex items-center justify-center shrink-0 shadow-md shadow-[#562FD6]/25">
                            <Globe class="w-5 h-5" />
                        </div>
                        <div>
                            <h1 class="text-lg font-bold text-slate-900 dark:text-white leading-tight">
                                VPN Hub MikroTik CHR (Multi-Segmen / Beda ISP)
                            </h1>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                Hubungkan server FreeRADIUS lokal Anda dengan MikroTik cabang di jaringan mana pun melalui MikroTik CHR IP Publik (WireGuard ROS v7 &amp; L2TP/SSTP ROS v6/v7).
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <span
                            :class="[
                                'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold',
                                liveVmStatus.connected
                                    ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                    : 'bg-slate-200/80 dark:bg-slate-800 text-slate-600 dark:text-slate-400',
                            ]"
                        >
                            <span
                                :class="[
                                    'w-2 h-2 rounded-full',
                                    liveVmStatus.connected ? 'bg-emerald-500 animate-pulse' : 'bg-slate-400',
                                ]"
                            />
                            <template v-if="liveVmStatus.connected">
                                Tunnel Aktif ({{ liveVmStatus.local_ip || hub?.server_vpn_ip }}<span v-if="liveVmStatus.ping_ms"> • {{ liveVmStatus.ping_ms }} ms</span>)
                            </template>
                            <template v-else>
                                Tunnel VM Belum Terhubung
                            </template>
                        </span>

                        <button
                            v-if="hub"
                            type="button"
                            :disabled="checkingStatus"
                            @click="refreshVmStatus"
                            class="p-2 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                            title="Cek status ping tunnel"
                        >
                            <RefreshCw :class="['w-4 h-4', checkingStatus && 'animate-spin']" />
                        </button>
                    </div>
                </div>

                <!-- Visual 3-node topology strip -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3 pt-1">
                    <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 p-3 flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-indigo-500/12 text-indigo-600 dark:text-indigo-400 flex items-center justify-center shrink-0">
                            <Server class="w-4 h-4" />
                        </div>
                        <div class="min-w-0">
                            <div class="text-[11px] font-bold text-slate-800 dark:text-slate-100">VM RadiusOps (Lokal)</div>
                            <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                                IP VPN: {{ hub?.server_vpn_ip || '10.99.0.2' }}
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 p-3 flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-cyan-500/12 text-cyan-600 dark:text-cyan-400 flex items-center justify-center shrink-0">
                            <Network class="w-4 h-4" />
                        </div>
                        <div class="min-w-0">
                            <div class="text-[11px] font-bold text-slate-800 dark:text-slate-100">CHR Hub (IP Publik)</div>
                            <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                                {{ hub?.public_host || 'Belum diatur' }} → {{ hub?.hub_vpn_ip || '10.99.0.1' }}
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 p-3 flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-emerald-500/12 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                            <Wifi class="w-4 h-4" />
                        </div>
                        <div class="min-w-0">
                            <div class="text-[11px] font-bold text-slate-800 dark:text-slate-100">MikroTik Cabang (Beda ISP)</div>
                            <div class="text-[11px] text-slate-500 dark:text-slate-400">
                                {{ peers.length }} router terdaftar ({{ hub?.subnet || '10.99.0.0/24' }})
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 1: Konfigurasi CHR VPN Hub & Kontrol Tunnel VM -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 shadow-xs overflow-hidden">
                <!-- Header & Primary Actions -->
                <div class="p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 dark:border-slate-800/80">
                    <div>
                        <h2 class="text-base font-bold text-slate-900 dark:text-white">
                            1. Konfigurasi MikroTik CHR (VPN Hub) &amp; Koneksi VM
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            Otomatis membuat WireGuard (ROS v7), PPP Profile khusus, L2TP/SSTP, &amp; SRCNAT di CHR via API.
                        </p>
                    </div>

                    <div v-if="hub" class="flex flex-wrap items-center gap-2 shrink-0">
                        <button
                            type="button"
                            @click="showHubForm = !showHubForm"
                            class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl text-xs font-bold border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer transition-colors"
                        >
                            <Settings2 class="w-3.5 h-3.5 text-[#562FD6] dark:text-[#A78BFA]" />
                            <span>{{ showHubForm ? 'Tutup Form' : 'Edit Hub' }}</span>
                        </button>

                        <button
                            type="button"
                            :disabled="syncingHub"
                            @click="syncHubToChr"
                            class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl text-xs font-bold border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer transition-colors disabled:opacity-60"
                        >
                            <Loader2 v-if="syncingHub" class="w-3.5 h-3.5 animate-spin" />
                            <RefreshCw v-else class="w-3.5 h-3.5" />
                            <span>Sync ke CHR</span>
                        </button>

                        <button
                            v-if="!liveVmStatus.connected"
                            type="button"
                            :disabled="connectingVm"
                            @click="connectVm"
                            class="inline-flex items-center gap-1.5 h-9 px-4 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-emerald-500 to-teal-500 hover:brightness-105 shadow-sm cursor-pointer disabled:opacity-60 transition-all"
                        >
                            <Loader2 v-if="connectingVm" class="w-3.5 h-3.5 animate-spin" />
                            <Link2 v-else class="w-3.5 h-3.5" />
                            <span>Hubungkan VPN VM</span>
                        </button>

                        <button
                            v-else
                            type="button"
                            :disabled="connectingVm"
                            @click="disconnectVm"
                            class="inline-flex items-center gap-1.5 h-9 px-4 rounded-xl text-xs font-bold text-rose-600 dark:text-rose-400 bg-rose-500/10 hover:bg-rose-500/20 cursor-pointer disabled:opacity-60 transition-colors"
                        >
                            <Unlink class="w-3.5 h-3.5" />
                            <span>Putus VPN VM</span>
                        </button>
                    </div>
                </div>

                <div class="p-5 sm:p-6 space-y-5">
                    <!-- Compact Hub Summary (shown when configured and form is collapsed) -->
                    <div v-if="hub && !showHubForm" class="space-y-4">
                        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                            <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 p-3">
                                <div class="text-[10.5px] font-semibold uppercase tracking-wider text-slate-400">Host &amp; API CHR</div>
                                <div class="text-xs font-bold font-mono text-slate-900 dark:text-white mt-1 truncate">{{ hub.public_host }}:{{ hub.api_port }}</div>
                                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">User: {{ hub.api_username }}</div>
                            </div>
                            <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 p-3">
                                <div class="text-[10.5px] font-semibold uppercase tracking-wider text-slate-400">Tunnel VM → CHR</div>
                                <div class="text-xs font-bold text-slate-900 dark:text-white mt-1 uppercase">{{ hub.vm_protocol }}</div>
                                <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400 mt-0.5">{{ hub.wg_interface }} • UDP {{ hub.wg_port }}</div>
                            </div>
                            <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 p-3">
                                <div class="text-[10.5px] font-semibold uppercase tracking-wider text-slate-400">Subnet &amp; IP</div>
                                <div class="text-xs font-bold font-mono text-slate-900 dark:text-white mt-1">{{ hub.subnet }}</div>
                                <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400 mt-0.5">CHR {{ hub.hub_vpn_ip }} • VM {{ hub.server_vpn_ip }}</div>
                            </div>
                            <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 p-3">
                                <div class="text-[10.5px] font-semibold uppercase tracking-wider text-slate-400">PPP Profile Khusus</div>
                                <div class="text-xs font-bold font-mono text-slate-900 dark:text-white mt-1 truncate">{{ hub.ppp_profile }}</div>
                                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">L2TP/SSTP siap di CHR</div>
                            </div>
                        </div>

                        <!-- WireGuard Public Keys with 1-click Copy -->
                        <div
                            v-if="hub.chr_wg_public_key || hub.server_wg_public_key"
                            class="grid grid-cols-1 md:grid-cols-2 gap-3"
                        >
                            <div class="rounded-xl bg-slate-50/80 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 px-3.5 py-2.5 flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-[10.5px] font-semibold text-slate-400 flex items-center gap-1">
                                        <KeyRound class="w-3 h-3 text-cyan-500" /> CHR WireGuard Public Key
                                    </div>
                                    <code class="block font-mono text-[11px] text-slate-700 dark:text-slate-200 truncate mt-0.5">{{ hub.chr_wg_public_key || 'Klik Sync ke CHR' }}</code>
                                </div>
                                <button
                                    v-if="hub.chr_wg_public_key"
                                    type="button"
                                    @click="copyText(hub.chr_wg_public_key, 'chr-pub')"
                                    class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-white hover:bg-slate-200/60 dark:hover:bg-slate-800 cursor-pointer shrink-0"
                                    title="Salin Public Key CHR"
                                >
                                    <Check v-if="copiedKey === 'chr-pub'" class="w-3.5 h-3.5 text-emerald-500" />
                                    <Copy v-else class="w-3.5 h-3.5" />
                                </button>
                            </div>

                            <div class="rounded-xl bg-slate-50/80 dark:bg-[#0e1427] border border-slate-200/70 dark:border-slate-800 px-3.5 py-2.5 flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-[10.5px] font-semibold text-slate-400 flex items-center gap-1">
                                        <KeyRound class="w-3 h-3 text-indigo-500" /> VM RadiusOps WireGuard Public Key
                                    </div>
                                    <code class="block font-mono text-[11px] text-slate-700 dark:text-slate-200 truncate mt-0.5">{{ hub.server_wg_public_key }}</code>
                                </div>
                                <button
                                    v-if="hub.server_wg_public_key"
                                    type="button"
                                    @click="copyText(hub.server_wg_public_key, 'vm-pub')"
                                    class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-white hover:bg-slate-200/60 dark:hover:bg-slate-800 cursor-pointer shrink-0"
                                    title="Salin Public Key VM"
                                >
                                    <Check v-if="copiedKey === 'vm-pub'" class="w-3.5 h-3.5 text-emerald-500" />
                                    <Copy v-else class="w-3.5 h-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Structured Edit Form (grouped cleanly into aligned sections) -->
                    <form v-if="showHubForm" @submit.prevent="saveHub" class="space-y-4">
                        <!-- Group A: Koneksi API CHR -->
                        <div class="rounded-xl bg-slate-50/70 dark:bg-[#0e1427]/80 border border-slate-200/80 dark:border-slate-800 p-4 space-y-3.5">
                            <div class="flex items-center gap-2">
                                <span class="w-5 h-5 rounded-md bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-extrabold flex items-center justify-center">A</span>
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-200">Koneksi API MikroTik CHR</span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nama VPN Hub <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.name" type="text" required :class="inputClass" placeholder="CHR-Jakarta-Hub" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Publik / Domain CHR <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.public_host" type="text" required :class="[inputClass, 'font-mono']" placeholder="103.x.x.x atau vpn.domain.com" />
                                    <p v-if="hubForm.errors.public_host" class="text-[11px] text-rose-500 mt-1">{{ hubForm.errors.public_host }}</p>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port API CHR <span class="text-rose-500">*</span></label>
                                    <input v-model.number="hubForm.api_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username API CHR <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.api_username" type="text" required :class="inputClass" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                        Password API CHR <span v-if="!hub" class="text-rose-500">*</span>
                                    </label>
                                    <div class="relative">
                                        <input
                                            v-model="hubForm.api_password"
                                            :type="showHubApiPass ? 'text' : 'password'"
                                            :required="!hub"
                                            :placeholder="hub?.has_api_password ? '•••••••• (kosongkan jika tetap)' : 'Password API CHR'"
                                            :class="[inputClass, 'pr-10']"
                                        />
                                        <button
                                            type="button"
                                            @click="showHubApiPass = !showHubApiPass"
                                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                        >
                                            <EyeOff v-if="showHubApiPass" class="w-4 h-4" />
                                            <Eye v-else class="w-4 h-4" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Group B: Jaringan & Tunnel VM -->
                        <div class="rounded-xl bg-slate-50/70 dark:bg-[#0e1427]/80 border border-slate-200/80 dark:border-slate-800 p-4 space-y-3.5">
                            <div class="flex items-center gap-2">
                                <span class="w-5 h-5 rounded-md bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 text-[11px] font-extrabold flex items-center justify-center">B</span>
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-200">Jaringan &amp; Tunnel VM → CHR</span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                                <div class="sm:col-span-2 lg:col-span-1">
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Protokol Tunnel VM <span class="text-rose-500">*</span></label>
                                    <AppSelect v-model="hubForm.vm_protocol" :options="vmProtocolOptions" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Subnet VPN <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.subnet" type="text" required :class="[inputClass, 'font-mono']" placeholder="10.99.0.0/24" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Gateway CHR <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.hub_vpn_ip" type="text" required :class="[inputClass, 'font-mono']" placeholder="10.99.0.1" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP VPN VM RadiusOps <span class="text-rose-500">*</span></label>
                                    <input v-model="hubForm.server_vpn_ip" type="text" required :class="[inputClass, 'font-mono']" placeholder="10.99.0.2" />
                                </div>
                            </div>
                        </div>

                        <!-- Group C: Collapsible Advanced Settings (WireGuard & PPP/L2TP) -->
                        <div class="rounded-xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                            <button
                                type="button"
                                @click="showAdvancedHub = !showAdvancedHub"
                                class="w-full px-4 py-3 bg-slate-50/70 dark:bg-[#0e1427]/80 flex items-center justify-between text-xs font-bold text-slate-700 dark:text-slate-200 hover:bg-slate-100/70 dark:hover:bg-slate-800/40 cursor-pointer transition-colors"
                            >
                                <span class="flex items-center gap-2">
                                    <span class="w-5 h-5 rounded-md bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-300 text-[11px] font-extrabold flex items-center justify-center">C</span>
                                    <span class="uppercase tracking-wider">Pengaturan Lanjutan (WireGuard, PPP Profile &amp; L2TP IPsec)</span>
                                </span>
                                <ChevronDown :class="['w-4 h-4 text-slate-400 transition-transform', showAdvancedHub && 'rotate-180']" />
                            </button>

                            <div v-if="showAdvancedHub" class="p-4 border-t border-slate-200/70 dark:border-slate-800 space-y-3.5 bg-white dark:bg-[#141a33]">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div>
                                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Interface WireGuard CHR <span class="text-rose-500">*</span></label>
                                        <input v-model="hubForm.wg_interface" type="text" required :class="[inputClass, 'font-mono']" placeholder="wg-radiusops" />
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port WireGuard (UDP) <span class="text-rose-500">*</span></label>
                                        <input v-model.number="hubForm.wg_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                                    <div>
                                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">PPP Profile VPN Khusus <span class="text-rose-500">*</span></label>
                                        <input v-model="hubForm.ppp_profile" type="text" required :class="[inputClass, 'font-mono']" placeholder="vpn-radiusops" />
                                        <p class="text-[10.5px] text-slate-400 mt-1">Dibuat khusus di CHR tanpa mengubah profile VPN lain</p>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username PPP VM Server <span class="text-rose-500">*</span></label>
                                        <input v-model="hubForm.server_ppp_username" type="text" required :class="[inputClass, 'font-mono']" placeholder="radiusops-server" />
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">L2TP IPsec Secret <span class="font-normal text-slate-400">(Opsional)</span></label>
                                        <div class="relative">
                                            <input
                                                v-model="hubForm.l2tp_ipsec_secret"
                                                :type="showIpsecPass ? 'text' : 'password'"
                                                :placeholder="hub?.has_l2tp_ipsec_secret ? '•••••••• (terpasang)' : 'Kosongkan jika tanpa IPsec'"
                                                :class="[inputClass, 'pr-10']"
                                            />
                                            <button
                                                type="button"
                                                @click="showIpsecPass = !showIpsecPass"
                                                class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                            >
                                                <EyeOff v-if="showIpsecPass" class="w-4 h-4" />
                                                <Eye v-else class="w-4 h-4" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Form Footer -->
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2 border-t border-slate-100 dark:border-slate-800">
                            <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 cursor-pointer select-none">
                                <input v-model="hubForm.sync_chr" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                                <span>Sekalian setup otomatis WireGuard &amp; L2TP/SSTP Server di MikroTik CHR via API</span>
                            </label>

                            <div class="flex items-center gap-2 shrink-0">
                                <button
                                    v-if="hub"
                                    type="button"
                                    @click="showHubForm = false"
                                    class="h-10 px-4 rounded-xl text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    :disabled="hubForm.processing"
                                    class="inline-flex items-center justify-center gap-2 h-10 px-5 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 shadow-md shadow-[#562FD6]/20 disabled:opacity-60 cursor-pointer"
                                >
                                    <Loader2 v-if="hubForm.processing" class="w-4 h-4 animate-spin" />
                                    <Save v-else class="w-4 h-4" />
                                    <span>Simpan &amp; Konfigurasi CHR Hub</span>
                                </button>
                            </div>
                        </div>
                    </form>

                    <!-- Sudoers setup helper for existing VMs -->
                    <div
                        v-if="isLinux && !canManageVmVpn"
                        class="rounded-xl bg-amber-500/[0.06] border border-amber-500/25 p-3.5 space-y-2"
                    >
                        <div class="text-xs font-bold text-amber-800 dark:text-amber-300 flex items-center gap-1.5">
                            <Terminal class="w-4 h-4" />
                            Aktifkan Auto-Connect VPN VM (jalankan sekali di SSH VM Ubuntu/Debian):
                        </div>
                        <div class="flex items-center gap-2">
                            <code class="flex-1 px-3 py-2 rounded-lg bg-[#0b1021] text-cyan-300 font-mono text-[11px] overflow-x-auto">{{ vpnSudoersCommand }}</code>
                            <button
                                type="button"
                                @click="copyText(vpnSudoersCommand, 'vpn-sudoers')"
                                class="p-2 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 cursor-pointer shrink-0"
                            >
                                <Check v-if="copiedKey === 'vpn-sudoers'" class="w-4 h-4 text-emerald-500" />
                                <Copy v-else class="w-4 h-4" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Manajemen Peer VPN & Remote Port Forwarding (3 Tabs) -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 shadow-xs overflow-hidden">
                <!-- Tab Header + Context Action Button -->
                <div class="p-4 sm:p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-slate-100 dark:border-slate-800">
                    <div class="flex flex-wrap items-center gap-1.5 bg-slate-100/80 dark:bg-[#0e1427] p-1 rounded-xl w-fit">
                        <button
                            type="button"
                            @click="activeTab = 'radius'"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-bold transition-all cursor-pointer',
                                activeTab === 'radius'
                                    ? 'bg-white dark:bg-[#1a2242] text-[#4A24B7] dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                            ]"
                        >
                            <Wifi class="w-3.5 h-3.5" />
                            <span>Router Cabang RADIUS ({{ peers.length }})</span>
                        </button>
                        <button
                            type="button"
                            @click="activeTab = 'remote'"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-bold transition-all cursor-pointer',
                                activeTab === 'remote'
                                    ? 'bg-white dark:bg-[#1a2242] text-[#4A24B7] dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                            ]"
                        >
                            <Monitor class="w-3.5 h-3.5" />
                            <span>VPN Remote Mandiri ({{ remotePeers.length }})</span>
                        </button>
                        <button
                            type="button"
                            @click="activeTab = 'ports'"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-bold transition-all cursor-pointer',
                                activeTab === 'ports'
                                    ? 'bg-white dark:bg-[#1a2242] text-[#4A24B7] dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                            ]"
                        >
                            <Share2 class="w-3.5 h-3.5" />
                            <span>Remote Ports / DST-NAT ({{ portForwards.length }})</span>
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <button
                            v-if="activeTab === 'radius'"
                            type="button"
                            :disabled="!hub"
                            @click="openPeerModal"
                            class="inline-flex items-center justify-center gap-2 h-9 px-4 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#0EA5C6] to-[#14C3D6] hover:brightness-105 shadow-sm disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Tambah Router Cabang</span>
                        </button>

                        <button
                            v-else-if="activeTab === 'remote'"
                            type="button"
                            :disabled="!hub"
                            @click="openRemoteModal"
                            class="inline-flex items-center justify-center gap-2 h-9 px-4 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 shadow-sm disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Buat Akun VPN Remote</span>
                        </button>

                        <button
                            v-else
                            type="button"
                            :disabled="!hub || (!peers.length && !remotePeers.length)"
                            @click="openPortModal()"
                            class="inline-flex items-center justify-center gap-2 h-9 px-4 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#6F4AE6] hover:brightness-105 shadow-sm disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Tambah Port DST-NAT</span>
                        </button>
                    </div>
                </div>

                <!-- TAB 1: Router Cabang RADIUS -->
                <div v-if="activeTab === 'radius'" class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 dark:bg-[#0e1427] text-[10.5px] uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-bold">Router Cabang</th>
                                <th class="px-4 py-3 font-bold">Protokol &amp; IP VPN</th>
                                <th class="px-4 py-3 font-bold">Remote DST-NAT (CHR)</th>
                                <th class="px-4 py-3 font-bold">Layanan &amp; Secret</th>
                                <th class="px-4 py-3 font-bold">Status</th>
                                <th class="px-4 py-3 font-bold text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="p in peers"
                                :key="p.id"
                                class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 transition-colors"
                            >
                                <td class="px-4 py-3">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ p.name }}</div>
                                    <div v-if="p.notes" class="text-[11px] text-slate-400 truncate max-w-[200px]">{{ p.notes }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2">
                                        <span :class="['px-2 py-0.5 rounded-full text-[10.5px] font-bold uppercase', protocolBadge(p.protocol)]">
                                            {{ p.protocol }}
                                        </span>
                                        <span class="font-mono font-bold text-slate-800 dark:text-slate-100">{{ p.vpn_ip }}</span>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <button
                                            v-if="p.nat_api_enabled && p.nat_api_port && hub?.public_host"
                                            type="button"
                                            @click="copyText(`${hub.public_host}:${p.nat_api_port}`, `nat-${p.id}`)"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 font-mono text-[10.5px] font-bold hover:bg-indigo-500/20 cursor-pointer"
                                            :title="`API → ${p.vpn_ip}:${p.api_port} (klik salin)`"
                                        >
                                            <span>API :{{ p.nat_api_port }}</span>
                                            <Check v-if="copiedKey === `nat-${p.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-3 h-3 opacity-70" />
                                        </button>

                                        <button
                                            v-for="pf in (p.port_forwards || [])"
                                            :key="pf.id"
                                            type="button"
                                            @click="copyText(`${hub?.public_host || ''}:${pf.public_port}`, `pf-${pf.id}`)"
                                            :class="[
                                                'inline-flex items-center gap-1 px-2 py-0.5 rounded-lg font-mono text-[10.5px] font-bold cursor-pointer',
                                                pf.is_active
                                                    ? 'bg-cyan-500/12 text-cyan-700 dark:text-cyan-300 hover:bg-cyan-500/20'
                                                    : 'bg-slate-200 dark:bg-slate-800 text-slate-400 line-through',
                                            ]"
                                            :title="`${pf.label} → ${pf.target_ip}:${pf.target_port} (klik salin ${hub?.public_host}:${pf.public_port})`"
                                        >
                                            <span>{{ pf.label }} :{{ pf.public_port }}</span>
                                            <Check v-if="copiedKey === `pf-${pf.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-3 h-3 opacity-70" />
                                        </button>

                                        <button
                                            type="button"
                                            @click="openPortModal(p)"
                                            class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-lg border border-dashed border-slate-300 dark:border-slate-700 text-[10.5px] font-semibold text-slate-500 hover:text-[#562FD6] hover:border-[#562FD6]/50 cursor-pointer"
                                            title="Tambah port remote (Winbox / WebFig / SSH / Custom)"
                                        >
                                            <Plus class="w-3 h-3" />
                                            <span>Port</span>
                                        </button>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-slate-700 dark:text-slate-200 uppercase text-[11px]">{{ p.service_type }}</div>
                                    <div class="text-[11px] font-mono text-slate-400">{{ p.radius_secret }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span
                                            :class="[
                                                'px-2 py-0.5 rounded-full text-[10.5px] font-bold',
                                                p.synced_to_chr
                                                    ? 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'
                                                    : 'bg-amber-500/12 text-amber-700 dark:text-amber-300',
                                            ]"
                                        >
                                            {{ p.synced_to_chr ? 'CHR OK' : 'Belum Sync' }}
                                        </span>
                                        <span
                                            v-if="p.in_nas"
                                            class="px-2 py-0.5 rounded-full text-[10.5px] font-bold bg-indigo-500/12 text-indigo-700 dark:text-indigo-300"
                                        >
                                            NAS Aktif
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <button
                                            type="button"
                                            @click="openScriptModal(p)"
                                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] hover:bg-[#562FD6]/20 cursor-pointer"
                                            title="Lihat & salin script terminal MikroTik"
                                        >
                                            <Code2 class="w-3.5 h-3.5" />
                                            <span>Script</span>
                                        </button>
                                        <button
                                            type="button"
                                            @click="syncPeer(p)"
                                            class="p-1.5 rounded-lg text-cyan-600 dark:text-cyan-400 hover:bg-cyan-500/15 cursor-pointer"
                                            title="Sync ulang ke CHR, NAS & Push Profil"
                                        >
                                            <RefreshCw class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="deletePeer(p)"
                                            :class="p.in_nas
                                                ? 'p-1.5 rounded-lg text-slate-300 dark:text-slate-600 cursor-not-allowed'
                                                : 'p-1.5 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer'"
                                            :title="p.in_nas
                                                ? 'Tidak dapat dihapus — hapus dulu di menu Router & NAS'
                                                : 'Hapus Tunnel VPN (bersihkan MikroTik cabang & CHR)'"
                                        >
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!peers.length">
                                <td colspan="6" class="px-4 py-10 text-center text-slate-400">
                                    {{
                                        hub
                                            ? 'Belum ada router cabang RADIUS. Klik "Tambah Router Cabang" untuk membuat tunnel & script MikroTik otomatis.'
                                            : 'Simpan konfigurasi MikroTik CHR VPN Hub di atas terlebih dahulu.'
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- TAB 2: Akun VPN Remote Mandiri (Non-RADIUS — Remote Winbox, WebFig, dll.) -->
                <div v-else-if="activeTab === 'remote'" class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 dark:bg-[#0e1427] text-[10.5px] uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-bold">Nama Perangkat / Akun</th>
                                <th class="px-4 py-3 font-bold">Protokol &amp; Akun VPN</th>
                                <th class="px-4 py-3 font-bold">IP VPN Statis</th>
                                <th class="px-4 py-3 font-bold">Akses Remote (DST-NAT CHR)</th>
                                <th class="px-4 py-3 font-bold">Status</th>
                                <th class="px-4 py-3 font-bold text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="r in remotePeers"
                                :key="r.id"
                                class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 transition-colors"
                            >
                                <td class="px-4 py-3">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ r.name }}</div>
                                    <div v-if="r.notes" class="text-[11px] text-slate-400 truncate max-w-[200px]">{{ r.notes }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <span :class="['px-2 py-0.5 rounded-full text-[10.5px] font-bold uppercase', protocolBadge(r.protocol)]">
                                        {{ r.protocol }}
                                    </span>
                                    <div v-if="r.ppp_username" class="text-[11px] font-mono text-slate-400 mt-0.5">{{ r.ppp_username }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono font-bold text-slate-800 dark:text-slate-100">
                                    {{ r.vpn_ip }}
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <button
                                            v-for="pf in (r.port_forwards || [])"
                                            :key="pf.id"
                                            type="button"
                                            @click="copyText(`${hub?.public_host || ''}:${pf.public_port}`, `rpf-${pf.id}`)"
                                            :class="[
                                                'inline-flex items-center gap-1 px-2 py-0.5 rounded-lg font-mono text-[10.5px] font-bold cursor-pointer',
                                                pf.is_active
                                                    ? 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA] hover:bg-[#562FD6]/20'
                                                    : 'bg-slate-200 dark:bg-slate-800 text-slate-400 line-through',
                                            ]"
                                            :title="`Klik salin ${hub?.public_host}:${pf.public_port} → ${pf.target_ip}:${pf.target_port}`"
                                        >
                                            <span>{{ pf.label }} :{{ pf.public_port }}</span>
                                            <Check v-if="copiedKey === `rpf-${pf.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-3 h-3 opacity-70" />
                                        </button>

                                        <button
                                            type="button"
                                            @click="openPortModal(r)"
                                            class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-lg border border-dashed border-slate-300 dark:border-slate-700 text-[10.5px] font-semibold text-slate-500 hover:text-[#562FD6] hover:border-[#562FD6]/50 cursor-pointer"
                                        >
                                            <Plus class="w-3 h-3" />
                                            <span>Port</span>
                                        </button>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <button
                                        type="button"
                                        @click="togglePeer(r)"
                                        :class="[
                                            'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10.5px] font-bold cursor-pointer transition-colors',
                                            r.is_active
                                                ? 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-500/20'
                                                : 'bg-slate-200 dark:bg-slate-800 text-slate-500 hover:bg-slate-300 dark:hover:bg-slate-700',
                                        ]"
                                        title="Klik untuk aktifkan / nonaktifkan di CHR"
                                    >
                                        <Power class="w-3 h-3" />
                                        <span>{{ r.is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                    </button>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <button
                                            type="button"
                                            @click="openScriptModal(r)"
                                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] hover:bg-[#562FD6]/20 cursor-pointer"
                                        >
                                            <Code2 class="w-3.5 h-3.5" />
                                            <span>Script</span>
                                        </button>
                                        <button
                                            type="button"
                                            @click="deletePeer(r)"
                                            class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer"
                                            title="Hapus akun VPN remote & semua rule DST-NAT-nya"
                                        >
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!remotePeers.length">
                                <td colspan="6" class="px-4 py-10 text-center text-slate-400">
                                    Belum ada akun VPN Remote mandiri. Klik "Buat Akun VPN Remote" untuk remote Winbox / WebFig / SSH router di luar RADIUS.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- TAB 3: Remote Ports / DST-NAT CHR Manager -->
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 dark:bg-[#0e1427] text-[10.5px] uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-bold">Layanan</th>
                                <th class="px-4 py-3 font-bold">Router / Peer VPN</th>
                                <th class="px-4 py-3 font-bold">Endpoint Remote Publik (Klik Salin)</th>
                                <th class="px-4 py-3 font-bold">Target Internal</th>
                                <th class="px-4 py-3 font-bold">Status CHR</th>
                                <th class="px-4 py-3 font-bold text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="pf in portForwards"
                                :key="pf.id"
                                class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 transition-colors"
                            >
                                <td class="px-4 py-3">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ pf.label }}</div>
                                    <div class="text-[10.5px] uppercase font-mono text-slate-400">{{ pf.protocol }} • {{ pf.service_preset }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-slate-800 dark:text-slate-200">{{ pf.peer_name }}</div>
                                    <div class="text-[11px] font-mono text-slate-400">{{ pf.peer_vpn_ip }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <button
                                        type="button"
                                        @click="copyText(`${hub?.public_host || ''}:${pf.public_port}`, `allpf-${pf.id}`)"
                                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] font-mono text-xs font-bold hover:bg-[#562FD6]/20 cursor-pointer"
                                        title="Klik untuk menyalin alamat remote Winbox/WebFig/SSH"
                                    >
                                        <span>{{ hub?.public_host }}:{{ pf.public_port }}</span>
                                        <Check v-if="copiedKey === `allpf-${pf.id}`" class="w-3.5 h-3.5 text-emerald-500" />
                                        <Copy v-else class="w-3.5 h-3.5 opacity-75" />
                                    </button>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-700 dark:text-slate-300">
                                    {{ pf.target_ip }}:{{ pf.target_port }}
                                </td>
                                <td class="px-4 py-3">
                                    <button
                                        type="button"
                                        @click="togglePortForward(pf)"
                                        :class="[
                                            'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10.5px] font-bold cursor-pointer transition-colors',
                                            pf.is_active
                                                ? 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-500/20'
                                                : 'bg-slate-200 dark:bg-slate-800 text-slate-500 hover:bg-slate-300 dark:hover:bg-slate-700',
                                        ]"
                                        title="Klik untuk aktifkan / jeda DST-NAT di CHR"
                                    >
                                        <Power class="w-3 h-3" />
                                        <span>{{ pf.is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                    </button>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        @click="deletePortForward(pf)"
                                        class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer"
                                        title="Hapus rule DST-NAT dari CHR"
                                    >
                                        <Trash2 class="w-3.5 h-3.5" />
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="!portForwards.length">
                                <td colspan="6" class="px-4 py-10 text-center text-slate-400">
                                    Belum ada rule Remote Port DST-NAT (Winbox / WebFig / SSH / Custom). Klik "Tambah Port DST-NAT" untuk membuat forwarding baru di CHR.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Modal: Buat Akun VPN Remote Mandiri -->
        <AppModal
            :show="showRemoteModal"
            title="Buat Akun VPN Remote Mandiri"
            subtitle="Akun VPN khusus remote Winbox, WebFig, SSH, atau perangkat di luar sistem RADIUS (otomatis dibuat di CHR)."
            max-width="xl"
            @close="showRemoteModal = false"
        >
            <form id="remote-peer-form" @submit.prevent="submitRemotePeer" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nama Perangkat / Lokasi *</label>
                        <input v-model="remoteForm.name" type="text" required :class="inputClass" placeholder="Contoh: OLT-Timur atau MikroTik-Rumah" />
                        <p v-if="remoteForm.errors.name" class="text-[11px] text-rose-500 mt-1">{{ remoteForm.errors.name }}</p>
                    </div>
                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Protokol VPN *</label>
                        <AppSelect v-model="remoteForm.protocol" :options="peerProtocolOptions" />
                    </div>

                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP VPN Statis *</label>
                        <input v-model="remoteForm.vpn_ip" type="text" required :class="[inputClass, 'font-mono']" />
                        <p v-if="remoteForm.errors.vpn_ip" class="text-[11px] text-rose-500 mt-1">{{ remoteForm.errors.vpn_ip }}</p>
                    </div>

                    <template v-if="remoteForm.protocol !== 'wireguard'">
                        <div class="sm:col-span-4">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username PPP <span class="font-normal text-slate-400">(Auto)</span></label>
                            <input v-model="remoteForm.ppp_username" type="text" :class="[inputClass, 'font-mono']" placeholder="Otomatis" />
                        </div>
                        <div class="sm:col-span-4">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Password PPP <span class="font-normal text-slate-400">(Auto)</span></label>
                            <input v-model="remoteForm.ppp_password" type="text" :class="[inputClass, 'font-mono']" placeholder="Otomatis acak" />
                        </div>
                    </template>
                    <div v-else class="sm:col-span-8 flex items-end pb-2 text-[11px] text-slate-500 dark:text-slate-400">
                        Pasangan kunci WireGuard (Private/Public Key) akan dibuat otomatis oleh panel.
                    </div>

                    <div class="sm:col-span-12">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Catatan <span class="font-normal text-slate-400">(Opsional)</span></label>
                        <input v-model="remoteForm.notes" type="text" :class="inputClass" placeholder="Catatan lokasi / pemilik router" />
                    </div>
                </div>

                <!-- Preset DST-NAT checkboxes -->
                <div class="rounded-xl border border-[#562FD6]/25 bg-[#562FD6]/[0.04] dark:bg-[#562FD6]/10 p-4 space-y-3">
                    <div class="text-xs font-bold text-slate-800 dark:text-slate-100">
                        Sekalian Buat Port Remote (DST-NAT otomatis di CHR):
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white dark:bg-[#0e1427] border border-slate-200 dark:border-slate-800 text-xs font-semibold cursor-pointer">
                            <input v-model="remoteForm.preset_winbox" type="checkbox" class="w-4 h-4 rounded text-[#562FD6]" />
                            <span>Winbox (8291)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white dark:bg-[#0e1427] border border-slate-200 dark:border-slate-800 text-xs font-semibold cursor-pointer">
                            <input v-model="remoteForm.preset_webfig" type="checkbox" class="w-4 h-4 rounded text-[#562FD6]" />
                            <span>WebFig (80)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white dark:bg-[#0e1427] border border-slate-200 dark:border-slate-800 text-xs font-semibold cursor-pointer">
                            <input v-model="remoteForm.preset_api" type="checkbox" class="w-4 h-4 rounded text-[#562FD6]" />
                            <span>API (8728)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white dark:bg-[#0e1427] border border-slate-200 dark:border-slate-800 text-xs font-semibold cursor-pointer">
                            <input v-model="remoteForm.preset_ssh" type="checkbox" class="w-4 h-4 rounded text-[#562FD6]" />
                            <span>SSH (22)</span>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-1">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-500 mb-1">Port Custom Label (Opsional)</label>
                            <input v-model="remoteForm.custom_label" type="text" :class="inputClass" placeholder="Misal: OLT Web" />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-500 mb-1">Port Target Custom</label>
                            <input v-model="remoteForm.custom_target_port" type="number" min="1" max="65535" :class="[inputClass, 'font-mono']" placeholder="8080" />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-500 mb-1">Port Publik CHR (Auto)</label>
                            <input v-model="remoteForm.custom_public_port" type="number" min="1024" max="65535" :class="[inputClass, 'font-mono']" :placeholder="String(nextPorts.custom)" />
                        </div>
                    </div>
                </div>

                <label class="flex items-center gap-2.5 text-xs font-medium text-slate-700 dark:text-slate-200 cursor-pointer">
                    <input v-model="remoteForm.sync_chr" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                    <span>Langsung push akun VPN &amp; rule DST-NAT ini ke MikroTik CHR via API</span>
                </label>
            </form>

            <template #footer>
                <button type="button" @click="showRemoteModal = false" class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer">
                    Batal
                </button>
                <button type="submit" form="remote-peer-form" :disabled="remoteForm.processing" class="inline-flex items-center gap-2 px-5 py-2 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 cursor-pointer disabled:opacity-60">
                    <Loader2 v-if="remoteForm.processing" class="w-4 h-4 animate-spin" />
                    <Plus v-else class="w-4 h-4" />
                    <span>Simpan &amp; Buat Akun</span>
                </button>
            </template>
        </AppModal>

        <!-- Modal: Tambah Rule Port Forwarding / DST-NAT CHR -->
        <AppModal
            :show="showPortModal"
            title="Tambah Port Forwarding / DST-NAT (CHR)"
            subtitle="Buka akses remote Winbox, WebFig, API, SSH, atau port custom melalui IP Publik MikroTik CHR."
            max-width="lg"
            @close="showPortModal = false"
        >
            <form id="pf-form" @submit.prevent="submitPortForward" class="space-y-4">
                <!-- Quick Preset Buttons -->
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Preset Cepat</label>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="pr in pfPresets"
                            :key="pr.value"
                            type="button"
                            @click="selectPfPreset(pr.value)"
                            :class="[
                                'px-3 py-1.5 rounded-xl text-xs font-bold border transition-all cursor-pointer',
                                portForm.service_preset === pr.value
                                    ? 'bg-[#562FD6] text-white border-[#562FD6] shadow-xs'
                                    : 'bg-white dark:bg-[#0e1427] text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-[#562FD6]/50',
                            ]"
                        >
                            {{ pr.label }} <span v-if="pr.value !== 'custom'" class="opacity-75 font-mono">({{ pr.targetPort }})</span>
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                    <div class="sm:col-span-12">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Router / Peer VPN Tujuan *</label>
                        <AppSelect
                            v-model="portForm.vpn_peer_id"
                            :options="allPeerOptions"
                            @update:model-value="onPortPeerChange"
                        />
                    </div>

                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nama / Label Layanan *</label>
                        <input v-model="portForm.label" type="text" required :class="inputClass" placeholder="Winbox / WebFig / OLT" />
                    </div>
                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Protokol *</label>
                        <AppSelect v-model="portForm.protocol" :options="pfProtocolOptions" />
                    </div>

                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port Publik CHR *</label>
                        <input v-model.number="portForm.public_port" type="number" min="1024" max="65535" required :class="[inputClass, 'font-mono']" />
                        <p v-if="portForm.errors.public_port" class="text-[11px] text-rose-500 mt-1">{{ portForm.errors.public_port }}</p>
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Target *</label>
                        <input v-model="portForm.target_ip" type="text" required :class="[inputClass, 'font-mono']" placeholder="10.99.0.10" />
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port Target *</label>
                        <input v-model.number="portForm.target_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                    </div>
                </div>

                <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 px-3.5 py-2.5 text-xs font-mono text-slate-600 dark:text-slate-300">
                    Akses Remote: <strong class="text-[#562FD6] dark:text-[#A78BFA]">{{ hub?.public_host || 'CHR' }}:{{ portForm.public_port }}</strong> → {{ portForm.target_ip || '10.99.0.x' }}:{{ portForm.target_port }} ({{ portForm.protocol.toUpperCase() }})
                </div>
            </form>

            <template #footer>
                <button type="button" @click="showPortModal = false" class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer">
                    Batal
                </button>
                <button type="submit" form="pf-form" :disabled="portForm.processing" class="inline-flex items-center gap-2 px-5 py-2 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 cursor-pointer disabled:opacity-60">
                    <Loader2 v-if="portForm.processing" class="w-4 h-4 animate-spin" />
                    <Plus v-else class="w-4 h-4" />
                    <span>Buat Rule DST-NAT</span>
                </button>
            </template>
        </AppModal>

        <!-- Modal: Tambah Router Cabang -->
        <AppModal
            :show="showPeerModal"
            title="Tambah Router MikroTik Cabang (VPN)"
            subtitle="Panel otomatis membuat key WireGuard / akun L2TP-SSTP di CHR dan menyiapkan script 1× paste."
            max-width="xl"
            @close="showPeerModal = false"
        >
            <form id="peer-form" @submit.prevent="submitPeer" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Nama Router Cabang *</label>
                        <input v-model="peerForm.name" type="text" required :class="inputClass" placeholder="Contoh: MikroTik-Cabang-Selatan" />
                        <p v-if="peerForm.errors.name" class="text-[11px] text-rose-500 mt-1">{{ peerForm.errors.name }}</p>
                    </div>
                    <div class="sm:col-span-6">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Protokol VPN *</label>
                        <AppSelect v-model="peerForm.protocol" :options="peerProtocolOptions" />
                    </div>

                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">IP VPN Statis *</label>
                        <input v-model="peerForm.vpn_ip" type="text" required :class="[inputClass, 'font-mono']" />
                        <p v-if="peerForm.errors.vpn_ip" class="text-[11px] text-rose-500 mt-1">{{ peerForm.errors.vpn_ip }}</p>
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Layanan *</label>
                        <AppSelect v-model="peerForm.service_type" :options="serviceTypeOptions" />
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">RADIUS Secret <span class="font-normal text-slate-400">(Auto jika kosong)</span></label>
                        <input v-model="peerForm.radius_secret" type="text" :class="[inputClass, 'font-mono']" placeholder="Otomatis acak" />
                    </div>

                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Port API Cabang</label>
                        <input v-model.number="peerForm.api_port" type="number" :class="[inputClass, 'font-mono']" />
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Username API Cabang</label>
                        <input v-model="peerForm.api_username" type="text" :class="inputClass" placeholder="admin" />
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Password API Cabang</label>
                        <input v-model="peerForm.api_password" type="password" :class="inputClass" placeholder="Opsional" />
                    </div>

                    <div class="sm:col-span-12">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Catatan <span class="font-normal text-slate-400">(Opsional)</span></label>
                        <input v-model="peerForm.notes" type="text" :class="inputClass" placeholder="Lokasi / ISP cabang" />
                    </div>
                </div>

                <div class="rounded-xl border border-[#562FD6]/25 bg-[#562FD6]/[0.04] dark:bg-[#562FD6]/10 p-3.5 space-y-2.5">
                    <label class="flex items-center gap-2.5 text-xs font-semibold text-slate-800 dark:text-slate-100 cursor-pointer">
                        <input v-model="peerForm.nat_api_enabled" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                        <span>Otomatis buat rule DST-NAT API di MikroTik CHR</span>
                    </label>
                    <div v-if="peerForm.nat_api_enabled" class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 dark:text-slate-300 mb-1">Port Publik DST-NAT di CHR *</label>
                            <input v-model.number="peerForm.nat_api_port" type="number" min="1024" max="65535" required :class="[inputClass, 'font-mono']" />
                            <p v-if="peerForm.errors.nat_api_port" class="text-[11px] text-rose-500 mt-1">{{ peerForm.errors.nat_api_port }}</p>
                        </div>
                        <div class="flex items-end pb-1.5 text-[11px] font-mono text-slate-500 dark:text-slate-400">
                            {{ hub?.public_host || 'CHR' }}:{{ peerForm.nat_api_port }} → {{ peerForm.vpn_ip }}:{{ peerForm.api_port }}
                        </div>
                    </div>
                </div>

                <div class="space-y-2 pt-1">
                    <label class="flex items-center gap-2.5 text-xs font-medium text-slate-700 dark:text-slate-200 cursor-pointer">
                        <input v-model="peerForm.sync_chr" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                        <span>Push peer / PPP secret + DST-NAT API ini otomatis ke MikroTik CHR via API</span>
                    </label>
                    <label class="flex items-center gap-2.5 text-xs font-medium text-slate-700 dark:text-slate-200 cursor-pointer">
                        <input v-model="peerForm.register_nas" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                        <span>Sekalian daftarkan ke menu <strong>Router &amp; NAS</strong> + tabel <code class="font-mono">nas</code> FreeRADIUS</span>
                    </label>
                </div>
            </form>

            <template #footer>
                <button
                    type="button"
                    @click="showPeerModal = false"
                    class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                >
                    Batal
                </button>
                <button
                    type="submit"
                    form="peer-form"
                    :disabled="peerForm.processing"
                    class="inline-flex items-center gap-2 px-5 py-2 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 cursor-pointer disabled:opacity-60"
                >
                    <Loader2 v-if="peerForm.processing" class="w-4 h-4 animate-spin" />
                    <Plus v-else class="w-4 h-4" />
                    <span>Simpan &amp; Buat Peer</span>
                </button>
            </template>
        </AppModal>

        <!-- Modal: Script Copy-Paste MikroTik Cabang -->
        <AppModal
            :show="showScriptModal"
            :title="scriptData ? `Script MikroTik — ${scriptData.peer_name}` : 'Memuat Script MikroTik...'"
            subtitle="Tempelkan langsung di New Terminal Winbox pada MikroTik cabang (sudah termasuk VPN client + FreeRADIUS + CoA)."
            max-width="2xl"
            @close="showScriptModal = false"
        >
            <div v-if="loadingScript" class="py-10 flex items-center justify-center gap-2 text-xs text-slate-400">
                <Loader2 class="w-5 h-5 animate-spin text-[#562FD6]" />
                <span>Menyiapkan script RouterOS...</span>
            </div>
            <div v-else-if="scriptData" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex items-center gap-2">
                        <span :class="['px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase', protocolBadge(scriptData.protocol)]">
                            {{ scriptData.protocol }}
                        </span>
                        <span class="font-mono text-slate-600 dark:text-slate-300">
                            {{ scriptData.vpn_ip }} → RADIUS {{ scriptData.server_vpn_ip }}
                        </span>
                    </div>
                    <button
                        type="button"
                        @click="copyText(scriptData.script, 'branch-script')"
                        class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl text-xs font-bold text-white bg-[#562FD6] hover:bg-[#4A24B7] cursor-pointer"
                    >
                        <Check v-if="copiedKey === 'branch-script'" class="w-3.5 h-3.5" />
                        <Copy v-else class="w-3.5 h-3.5" />
                        <span>{{ copiedKey === 'branch-script' ? 'Tersalin!' : 'Salin Script' }}</span>
                    </button>
                </div>

                <pre class="p-4 rounded-xl bg-[#0b1021] text-emerald-300 font-mono text-[11.5px] leading-relaxed overflow-x-auto max-h-[420px] whitespace-pre">{{ scriptData.script }}</pre>
            </div>
        </AppModal>
    </AppLayout>
</template>
