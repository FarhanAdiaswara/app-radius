<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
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
    Lock,
    Monitor,
    Network,
    Pencil,
    Plus,
    Power,
    RefreshCw,
    Router as RouterIcon,
    Save,
    Search,
    Server,
    Settings2,
    Share2,
    Shield,
    Shuffle,
    Terminal,
    Trash2,
    Unlink,
    Wifi,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';
import { useToast } from '../../Composables/useToast';

const props = defineProps({
    hub: { type: Object, default: null },
    peers: { type: Array, default: () => [] },
    remotePeers: { type: Array, default: () => [] },
    portForwards: { type: Array, default: () => [] },
    nextVpnIp: { type: String, default: '10.99.0.10' },
    nextNatApiPort: { type: Number, default: 20000 },
    nextPorts: { type: Object, default: () => ({}) },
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
const showPeerApiPass = ref(false);

// Active workspace tab: 'radius' | 'remote' | 'ports'
const activeTab = ref('radius');
// Collapsible Hub drawer: open automatically only when Hub has not been configured yet
const showHubPanel = ref(!props.hub);
const editingHub = ref(!props.hub);
const showAdvancedHub = ref(false);

// Modals & Edit states
const showPeerModal = ref(false);
const editingPeer = ref(null);
const showRemoteModal = ref(false);
const editingRemotePeer = ref(null);
const showPortModal = ref(false);
const editingPortForward = ref(null);
const showScriptModal = ref(false);
const scriptData = ref(null);
const loadingScript = ref(false);
const scriptSyncState = ref('idle'); // 'idle' | 'watching' | 'synced'
const scriptSyncMessage = ref('');
const copiedKey = ref('');
let scriptPollTimer = null;
let pendingPollTimer = null;
let pendingPollBusy = false;

// Search per tab
const searchRadius = ref('');
const searchRemote = ref('');
const searchPorts = ref('');

const currentSearch = computed({
    get: () => {
        if (activeTab.value === 'remote') return searchRemote.value;
        if (activeTab.value === 'ports') return searchPorts.value;
        return searchRadius.value;
    },
    set: (val) => {
        if (activeTab.value === 'remote') searchRemote.value = val;
        else if (activeTab.value === 'ports') searchPorts.value = val;
        else searchRadius.value = val;
    },
});

const filteredRadiusPeers = computed(() => {
    const q = searchRadius.value.trim().toLowerCase();
    if (!q) return props.peers;
    return props.peers.filter((p) => {
        const hay = [
            p.name,
            p.vpn_ip,
            p.protocol,
            p.service_type,
            p.notes,
            p.nat_api_port ? String(p.nat_api_port) : '',
            ...(p.port_forwards || []).map((pf) => `${pf.label} ${pf.public_port}`),
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return hay.includes(q);
    });
});

const filteredRemotePeers = computed(() => {
    const q = searchRemote.value.trim().toLowerCase();
    if (!q) return props.remotePeers;
    return props.remotePeers.filter((p) => {
        const hay = [
            p.name,
            p.vpn_ip,
            p.protocol,
            p.ppp_username,
            p.notes,
            ...(p.port_forwards || []).map((pf) => `${pf.label} ${pf.public_port}`),
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return hay.includes(q);
    });
});

const filteredPortForwards = computed(() => {
    const q = searchPorts.value.trim().toLowerCase();
    if (!q) return props.portForwards;
    return props.portForwards.filter((pf) => {
        const hay = [
            pf.label,
            pf.service_preset,
            pf.peer_name,
            pf.peer_vpn_ip,
            pf.target_ip,
            String(pf.public_port),
            String(pf.target_port),
            pf.protocol,
            pf.notes,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return hay.includes(q);
    });
});

const {
    currentPage: radiusPage,
    perPage: radiusPerPage,
    paginatedItems: paginatedRadiusPeers,
} = useTablePagination('vpn-radius-peers', filteredRadiusPeers, {
    defaultPerPage: 10,
    resetOn: [searchRadius],
});

const {
    currentPage: remotePage,
    perPage: remotePerPage,
    paginatedItems: paginatedRemotePeers,
} = useTablePagination('vpn-remote-peers', filteredRemotePeers, {
    defaultPerPage: 10,
    resetOn: [searchRemote],
});

const {
    currentPage: portsPage,
    perPage: portsPerPage,
    paginatedItems: paginatedPortForwards,
} = useTablePagination('vpn-port-forwards', filteredPortForwards, {
    defaultPerPage: 10,
    resetOn: [searchPorts],
});

// KPI metrics
const activeNasCount = computed(() => props.peers.filter((p) => p.in_nas).length);
const activeRemoteCount = computed(() => props.remotePeers.filter((p) => p.is_active).length);
const activePortsCount = computed(() => props.portForwards.filter((pf) => pf.is_active).length);

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const vmProtocolOptions = [
    { value: 'wireguard', label: 'WireGuard (Rekomendasi — CHR RouterOS v7)' },
    { value: 'sstp', label: 'SSTP (CHR RouterOS v6 & v7)' },
    { value: 'l2tp', label: 'L2TP (CHR RouterOS v6 & v7)' },
];

const peerProtocolOptions = [
    { value: 'wireguard', label: 'WireGuard (RouterOS v7)' },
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
    radius_secret: '',
    service_type: 'both',
    coa_port: 3799,
    api_port: 8728,
    api_username: 'admin',
    api_password: '',
    nat_api_enabled: true,
    notes: '',
    sync_chr: true,
    register_nas: true,
});

const remoteForm = useForm({
    name: '',
    protocol: 'l2tp',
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
    target_ip: '',
    target_port: 8291,
    notes: '',
    sync_chr: true,
});

const allPeerOptions = computed(() => [
    ...props.peers.map((p) => ({ value: p.id, label: `[RADIUS] ${p.name} (${p.vpn_ip})`, vpn_ip: p.vpn_ip })),
    ...props.remotePeers.map((p) => ({ value: p.id, label: `[Remote] ${p.name} (${p.vpn_ip})`, vpn_ip: p.vpn_ip })),
]);

const inputClass =
    'w-full h-10 px-3.5 rounded-xl border border-slate-200 dark:border-slate-700/80 bg-white dark:bg-[#0e1427] text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#562FD6]/30 focus:border-[#562FD6]/50 transition-colors';

const sectionCardClass =
    'rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3.5';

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

const toggleHubPanel = (openEdit = false) => {
    if (!showHubPanel.value) {
        showHubPanel.value = true;
        editingHub.value = openEdit || !props.hub;
    } else if (openEdit && !editingHub.value) {
        editingHub.value = true;
    } else {
        showHubPanel.value = false;
        editingHub.value = false;
    }
};

const saveHub = () => {
    hubForm.post('/radius/vpn/hub', {
        preserveScroll: true,
        onSuccess: () => {
            hubForm.api_password = '';
            hubForm.l2tp_ipsec_secret = '';
            editingHub.value = false;
            showHubPanel.value = false;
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
    editingPeer.value = null;
    peerForm.reset();
    peerForm.clearErrors();
    peerForm.protocol = props.hub?.vm_protocol === 'wireguard' ? 'wireguard' : 'l2tp';
    peerForm.service_type = 'both';
    peerForm.coa_port = 3799;
    peerForm.api_port = 8728;
    peerForm.api_username = 'admin';
    peerForm.nat_api_enabled = true;
    peerForm.sync_chr = true;
    peerForm.register_nas = true;
    showPeerApiPass.value = false;
    showPeerModal.value = true;
};

const openEditPeerModal = (peer) => {
    editingPeer.value = peer;
    peerForm.reset();
    peerForm.clearErrors();
    peerForm.name = peer.name || '';
    peerForm.protocol = peer.protocol || 'wireguard';
    peerForm.radius_secret = peer.radius_secret || '';
    peerForm.service_type = peer.service_type || 'both';
    peerForm.coa_port = peer.coa_port || 3799;
    peerForm.api_port = peer.api_port || 8728;
    peerForm.api_username = peer.api_username || 'admin';
    peerForm.api_password = '';
    peerForm.nat_api_enabled = Boolean(peer.nat_api_enabled);
    peerForm.notes = peer.notes || '';
    peerForm.sync_chr = true;
    peerForm.register_nas = Boolean(peer.in_nas);
    showPeerApiPass.value = false;
    showPeerModal.value = true;
};

const submitPeer = () => {
    if (editingPeer.value) {
        peerForm.put(`/radius/vpn/peers/${editingPeer.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showPeerModal.value = false;
                editingPeer.value = null;
            },
        });
        return;
    }

    peerForm.post('/radius/vpn/peers', {
        preserveScroll: true,
        onSuccess: () => {
            showPeerModal.value = false;
            activeTab.value = 'radius';
        },
    });
};

const openRemoteModal = () => {
    editingRemotePeer.value = null;
    remoteForm.reset();
    remoteForm.clearErrors();
    remoteForm.protocol = props.hub?.vm_protocol === 'wireguard' ? 'wireguard' : 'l2tp';
    remoteForm.sync_chr = true;
    remoteForm.preset_winbox = true;
    showRemoteModal.value = true;
};

const openEditRemoteModal = (peer) => {
    editingRemotePeer.value = peer;
    remoteForm.reset();
    remoteForm.clearErrors();
    remoteForm.name = peer.name || '';
    remoteForm.protocol = peer.protocol || 'l2tp';
    remoteForm.ppp_username = peer.ppp_username || '';
    remoteForm.ppp_password = '';
    remoteForm.notes = peer.notes || '';
    remoteForm.sync_chr = true;
    showRemoteModal.value = true;
};

const submitRemotePeer = () => {
    if (editingRemotePeer.value) {
        remoteForm.put(`/radius/vpn/peers/${editingRemotePeer.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showRemoteModal.value = false;
                editingRemotePeer.value = null;
            },
        });
        return;
    }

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
};

const openPortModal = (preselectPeer = null) => {
    editingPortForward.value = null;
    portForm.reset();
    portForm.clearErrors();
    selectPfPreset('winbox');
    const target = preselectPeer || props.peers[0] || props.remotePeers[0] || null;
    if (target) {
        portForm.vpn_peer_id = target.id;
        portForm.target_ip = target.vpn_ip;
    }
    portForm.sync_chr = true;
    showPortModal.value = true;
};

const openEditPortModal = (pf) => {
    editingPortForward.value = pf;
    portForm.reset();
    portForm.clearErrors();
    portForm.vpn_peer_id = pf.vpn_peer_id;
    portForm.service_preset = pf.service_preset || 'custom';
    portForm.label = pf.label || '';
    portForm.protocol = pf.protocol || 'tcp';
    portForm.target_ip = pf.target_ip || pf.peer_vpn_ip || '';
    portForm.target_port = pf.target_port || 8291;
    portForm.notes = pf.notes || '';
    portForm.sync_chr = true;
    showPortModal.value = true;
};

const onPortPeerChange = (peerId) => {
    const found = allPeerOptions.value.find((p) => String(p.value) === String(peerId));
    if (found) {
        portForm.target_ip = found.vpn_ip;
    }
};

const submitPortForward = () => {
    if (editingPortForward.value) {
        portForm.put(`/radius/vpn/port-forwards/${editingPortForward.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showPortModal.value = false;
                editingPortForward.value = null;
            },
        });
        return;
    }

    portForm.post('/radius/vpn/port-forwards', {
        preserveScroll: true,
        onSuccess: () => {
            showPortModal.value = false;
        },
    });
};

const stopScriptPoll = () => {
    if (scriptPollTimer) {
        clearInterval(scriptPollTimer);
        scriptPollTimer = null;
    }
};

const runAutoSyncPeerProfiles = async (peerId, silent = false) => {
    try {
        const res = await fetch(`/radius/vpn/peers/${peerId}/auto-sync-profiles`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (res.ok && data?.synced) {
            if (scriptData.value && scriptData.value.peer_id === peerId) {
                scriptData.value.profiles_synced = true;
                scriptSyncState.value = 'synced';
                scriptSyncMessage.value = data.message || 'Profil otomatis tersinkron ke MikroTik!';
                stopScriptPoll();
            }
            if (!silent || data.created > 0) {
                toast.success(data.message || 'Profil otomatis di-push ke MikroTik cabang!');
            }
            router.reload({ only: ['peers'], preserveScroll: true });
            return true;
        }
    } catch {
        // Ignore transient network errors while waiting for branch VPN to come up
    }
    return false;
};

const startScriptProfileWatcher = (data) => {
    stopScriptPoll();
    if (!data || data.purpose === 'remote') {
        scriptSyncState.value = 'idle';
        scriptSyncMessage.value = '';
        return;
    }
    if (data.profiles_synced) {
        scriptSyncState.value = 'synced';
        scriptSyncMessage.value = 'Profil sistem RadiusOps sudah tersinkron di MikroTik cabang ini.';
        return;
    }

    scriptSyncState.value = 'watching';
    scriptSyncMessage.value = 'Menunggu VPN cabang terhubung... Sistem akan otomatis push profil Hotspot/PPPoE begitu VPN aktif.';

    scriptPollTimer = setInterval(async () => {
        if (!showScriptModal.value || !scriptData.value || scriptData.value.profiles_synced) {
            stopScriptPoll();
            return;
        }
        await runAutoSyncPeerProfiles(scriptData.value.peer_id, false);
    }, 5000);
};

const openScriptModal = async (peer) => {
    stopScriptPoll();
    loadingScript.value = true;
    scriptData.value = null;
    scriptSyncState.value = 'idle';
    scriptSyncMessage.value = '';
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
        startScriptProfileWatcher(data);
    } catch (err) {
        toast.error(err.message || 'Gagal memuat script MikroTik.');
        showScriptModal.value = false;
    } finally {
        loadingScript.value = false;
    }
};

const closeScriptModal = () => {
    stopScriptPoll();
    showScriptModal.value = false;
};

onMounted(() => {
    pendingPollTimer = setInterval(async () => {
        if (document.hidden || pendingPollBusy || showScriptModal.value) return;
        const pending = props.peers.filter((p) => p.in_nas && !p.profiles_synced && p.is_active);
        if (pending.length === 0) return;

        pendingPollBusy = true;
        try {
            for (const p of pending) {
                await runAutoSyncPeerProfiles(p.id, false);
            }
        } finally {
            pendingPollBusy = false;
        }
    }, 10000);
});

onBeforeUnmount(() => {
    stopScriptPoll();
    if (pendingPollTimer) {
        clearInterval(pendingPollTimer);
        pendingPollTimer = null;
    }
});

const syncPeer = (peer) => {
    router.post(`/radius/vpn/peers/${peer.id}/sync`, {}, { preserveScroll: true });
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
        message: 'Rule port forwarding ini akan dihapus otomatis dari firewall NAT MikroTik CHR dan panel.',
        detail: `${pf.label} (${props.hub?.public_host}:${pf.public_port} → ${pf.target_ip}:${pf.target_port})`,
        confirmText: 'Ya, Hapus Rule',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/vpn/port-forwards/${pf.id}`, { preserveScroll: true });
};

const deletePeer = async (peer) => {
    if (peer.in_nas) {
        toast.warning(
            `Tunnel "${peer.name}" (${peer.vpn_ip}) tidak dapat dihapus karena masih terdaftar di menu Router & NAS. Hapus dulu di Router & NAS.`,
            { title: 'Masih Terdaftar di NAS' }
        );
        return;
    }

    const isRemote = peer.purpose === 'remote';
    const ok = await confirmDialog({
        title: isRemote ? 'Hapus Akun VPN Remote?' : 'Hapus Tunnel VPN Cabang?',
        message: isRemote
            ? 'Akun VPN dan seluruh rule DST-NAT terkait di MikroTik CHR akan dihapus otomatis.'
            : 'Konfigurasi VPN client & route di MikroTik cabang (via scheduler otomatis 2 detik) serta peer + DST-NAT di MikroTik CHR akan dihapus.',
        detail: `${peer.name} (${peer.vpn_ip} • ${peer.protocol.toUpperCase()})`,
        confirmText: isRemote ? 'Ya, Hapus Akun' : 'Ya, Hapus Tunnel',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/vpn/peers/${peer.id}`, { preserveScroll: true });
};

const protocolBadgeClass = (proto) => {
    if (proto === 'wireguard') return 'bg-violet-500/10 text-violet-700 dark:text-violet-300 border-violet-500/20';
    if (proto === 'sstp') return 'bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-500/20';
    return 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/20';
};

const presetBadgeClass = (preset) => {
    if (preset === 'winbox') return 'bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 border-indigo-500/20';
    if (preset === 'webfig') return 'bg-cyan-500/10 text-cyan-700 dark:text-cyan-300 border-cyan-500/20';
    if (preset === 'api') return 'bg-purple-500/10 text-purple-700 dark:text-purple-300 border-purple-500/20';
    if (preset === 'ssh') return 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20';
    return 'bg-slate-500/10 text-slate-700 dark:text-slate-300 border-slate-500/20';
};

watch(
    () => props.vmStatus,
    (val) => {
        if (val) liveVmStatus.value = { ...val };
    },
    { deep: true }
);
</script>

<template>
    <Head title="VPN Hub CHR & Remote Access" />

    <AppLayout title="VPN Hub CHR">
        <div class="space-y-5">
            <!-- Top Compact Command Header -->
            <div class="rounded-3xl bg-white dark:bg-[#13182E] border border-slate-200/80 dark:border-slate-800/80 shadow-sm px-5 py-4">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5 min-w-0">
                        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#1BB9C8] text-white flex items-center justify-center shadow-md shadow-[#562FD6]/20 shrink-0">
                            <Globe class="w-5 h-5" />
                        </div>
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-base sm:text-lg font-extrabold text-[#1B1642] dark:text-white tracking-tight truncate">
                                    VPN Hub &amp; Remote Access
                                </h2>
                                <span
                                    v-if="hub"
                                    class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold border"
                                    :class="liveVmStatus.connected
                                        ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/25'
                                        : 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/25'"
                                >
                                    <span
                                        class="w-1.5 h-1.5 rounded-full"
                                        :class="liveVmStatus.connected ? 'bg-emerald-500 animate-pulse' : 'bg-amber-500'"
                                    />
                                    <template v-if="liveVmStatus.connected">
                                        Tunnel Aktif · {{ liveVmStatus.local_ip || hub.server_vpn_ip }}
                                        <span v-if="liveVmStatus.ping_ms !== null && liveVmStatus.ping_ms !== undefined" class="opacity-75">
                                            ({{ liveVmStatus.ping_ms }} ms)
                                        </span>
                                    </template>
                                    <template v-else>Tunnel VM Offline</template>
                                </span>
                            </div>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5 truncate">
                                Manajemen tunnel lintas ISP, akun VPN remote, &amp; DST-NAT CHR dengan IP &amp; port acak otomatis.
                            </p>
                        </div>
                    </div>

                    <!-- Compact Header Actions -->
                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <button
                            v-if="hub"
                            type="button"
                            :disabled="checkingStatus"
                            @click="refreshVmStatus"
                            class="h-9 px-2.5 rounded-xl border border-slate-200 dark:border-slate-700/80 bg-white dark:bg-[#0e1427] hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 text-xs font-semibold inline-flex items-center gap-1.5 transition-colors cursor-pointer"
                            title="Cek status tunnel VM"
                        >
                            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': checkingStatus }" />
                        </button>

                        <button
                            v-if="hub"
                            type="button"
                            @click="toggleHubPanel(false)"
                            :class="[
                                'h-9 px-3 rounded-xl border text-xs font-semibold inline-flex items-center gap-1.5 transition-colors cursor-pointer',
                                showHubPanel
                                    ? 'border-[#562FD6]/40 bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]'
                                    : 'border-slate-200 dark:border-slate-700/80 bg-white dark:bg-[#0e1427] hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200',
                            ]"
                        >
                            <Settings2 class="w-3.5 h-3.5" />
                            <span>Pengaturan Hub</span>
                            <ChevronDown class="w-3.5 h-3.5 transition-transform" :class="{ 'rotate-180': showHubPanel }" />
                        </button>

                        <button
                            v-if="hub"
                            type="button"
                            :disabled="syncingHub"
                            @click="syncHubToChr"
                            class="h-9 px-3 rounded-xl border border-slate-200 dark:border-slate-700/80 bg-white dark:bg-[#0e1427] hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold inline-flex items-center gap-1.5 disabled:opacity-60 transition-colors cursor-pointer"
                        >
                            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncingHub }" />
                            <span>Sync CHR</span>
                        </button>

                        <button
                            v-if="hub && !liveVmStatus.connected"
                            type="button"
                            :disabled="connectingVm"
                            @click="connectVm"
                            class="h-9 px-3.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-sm shadow-emerald-600/25 disabled:opacity-60 transition-colors cursor-pointer"
                        >
                            <Loader2 v-if="connectingVm" class="w-3.5 h-3.5 animate-spin" />
                            <Link2 v-else class="w-3.5 h-3.5" />
                            <span>Aktifkan VPN VM</span>
                        </button>

                        <button
                            v-else-if="hub && liveVmStatus.connected"
                            type="button"
                            :disabled="connectingVm"
                            @click="disconnectVm"
                            class="h-9 px-3 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 hover:bg-rose-100 dark:hover:bg-rose-500/20 text-rose-700 dark:text-rose-300 text-xs font-semibold inline-flex items-center gap-1.5 disabled:opacity-60 transition-colors cursor-pointer"
                        >
                            <Unlink class="w-3.5 h-3.5" />
                            <span>Putus VPN</span>
                        </button>
                    </div>
                </div>

                <!-- Sudoers Notice (Linux only when needed) -->
                <div
                    v-if="isLinux && !canManageVmVpn"
                    class="mt-3.5 px-3.5 py-2.5 rounded-xl border border-amber-200/80 dark:border-amber-500/30 bg-amber-50/70 dark:bg-amber-500/10 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[11px] text-amber-800 dark:text-amber-300"
                >
                    <span>Izin sudo <code>vpn-tunnel.sh</code> belum aktif di VM. Jalankan perintah ini sekali via SSH:</span>
                    <button
                        type="button"
                        @click="copyText(vpnSudoersCommand, 'sudoers')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 font-semibold shrink-0 cursor-pointer"
                    >
                        <Check v-if="copiedKey === 'sudoers'" class="w-3 h-3" />
                        <Copy v-else class="w-3 h-3" />
                        <span>Salin Perintah Sudoers</span>
                    </button>
                </div>
            </div>

            <!-- 4 KPI Overview Cards -->
            <div v-if="hub" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5">
                <!-- Card 1: CHR Hub -->
                <button
                    type="button"
                    @click="toggleHubPanel(false)"
                    class="text-left rounded-2xl bg-white dark:bg-[#13182E] border border-slate-200/80 dark:border-slate-800/80 hover:border-[#562FD6]/35 p-4 transition-all shadow-sm cursor-pointer group"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">CHR Hub Publik</span>
                        <span
                            class="px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase border"
                            :class="protocolBadgeClass(hub.vm_protocol)"
                        >
                            {{ hub.vm_protocol }}
                        </span>
                    </div>
                    <p class="mt-2 text-sm font-extrabold font-mono text-[#1B1642] dark:text-white truncate group-hover:text-[#562FD6] dark:group-hover:text-[#A78BFA] transition-colors">
                        {{ hub.public_host }}
                    </p>
                    <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400 font-mono truncate">
                        Subnet {{ hub.subnet }} · GW {{ hub.hub_vpn_ip }}
                    </p>
                </button>

                <!-- Card 2: RADIUS Branch Routers -->
                <button
                    type="button"
                    @click="activeTab = 'radius'"
                    :class="[
                        'text-left rounded-2xl bg-white dark:bg-[#13182E] border p-4 transition-all shadow-sm cursor-pointer',
                        activeTab === 'radius'
                            ? 'border-[#562FD6]/50 ring-2 ring-[#562FD6]/10'
                            : 'border-slate-200/80 dark:border-slate-800/80 hover:border-slate-300 dark:hover:border-slate-700',
                    ]"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Router Cabang RADIUS</span>
                        <div class="w-7 h-7 rounded-lg bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center">
                            <Wifi class="w-3.5 h-3.5" />
                        </div>
                    </div>
                    <p class="mt-1.5 text-2xl font-extrabold text-[#1B1642] dark:text-white leading-none">
                        {{ peers.length }}
                    </p>
                    <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                        {{ activeNasCount }} aktif di FreeRADIUS NAS
                    </p>
                </button>

                <!-- Card 3: Standalone Remote VPN -->
                <button
                    type="button"
                    @click="activeTab = 'remote'"
                    :class="[
                        'text-left rounded-2xl bg-white dark:bg-[#13182E] border p-4 transition-all shadow-sm cursor-pointer',
                        activeTab === 'remote'
                            ? 'border-[#562FD6]/50 ring-2 ring-[#562FD6]/10'
                            : 'border-slate-200/80 dark:border-slate-800/80 hover:border-slate-300 dark:hover:border-slate-700',
                    ]"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">VPN Remote Mandiri</span>
                        <div class="w-7 h-7 rounded-lg bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 flex items-center justify-center">
                            <Monitor class="w-3.5 h-3.5" />
                        </div>
                    </div>
                    <p class="mt-1.5 text-2xl font-extrabold text-[#1B1642] dark:text-white leading-none">
                        {{ remotePeers.length }}
                    </p>
                    <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                        {{ activeRemoteCount }} akun aktif (non-RADIUS)
                    </p>
                </button>

                <!-- Card 4: Remote Ports / DST-NAT -->
                <button
                    type="button"
                    @click="activeTab = 'ports'"
                    :class="[
                        'text-left rounded-2xl bg-white dark:bg-[#13182E] border p-4 transition-all shadow-sm cursor-pointer',
                        activeTab === 'ports'
                            ? 'border-[#562FD6]/50 ring-2 ring-[#562FD6]/10'
                            : 'border-slate-200/80 dark:border-slate-800/80 hover:border-slate-300 dark:hover:border-slate-700',
                    ]"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Remote Ports (DST-NAT)</span>
                        <div class="w-7 h-7 rounded-lg bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 flex items-center justify-center">
                            <Share2 class="w-3.5 h-3.5" />
                        </div>
                    </div>
                    <p class="mt-1.5 text-2xl font-extrabold text-[#1B1642] dark:text-white leading-none">
                        {{ portForwards.length }}
                    </p>
                    <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                        {{ activePortsCount }} aktif · Port acak sistem
                    </p>
                </button>
            </div>

            <!-- Collapsible CHR Hub Configuration & Keys Panel -->
            <div
                v-if="showHubPanel || !hub"
                class="rounded-3xl bg-white dark:bg-[#13182E] border border-slate-200/80 dark:border-slate-800/80 shadow-sm overflow-hidden"
            >
                <div class="px-5 py-4 border-b border-slate-100 dark:border-slate-800/80 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-xl bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center">
                            <Server class="w-4 h-4" />
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-[#1B1642] dark:text-white">
                                {{ hub ? 'Detail & Konfigurasi MikroTik CHR Hub' : 'Setup Awal MikroTik CHR (VPN Hub)' }}
                            </h3>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Otomatis membuat WireGuard (ROS v7), PPP Profile khusus, L2TP/SSTP, &amp; SRCNAT di CHR via API.
                            </p>
                        </div>
                    </div>

                    <div v-if="hub" class="flex items-center gap-2">
                        <button
                            type="button"
                            @click="editingHub = !editingHub"
                            class="h-8 px-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427] hover:bg-slate-50 dark:hover:bg-slate-800 text-xs font-semibold text-slate-700 dark:text-slate-200 inline-flex items-center gap-1.5 cursor-pointer"
                        >
                            <Settings2 class="w-3.5 h-3.5" />
                            <span>{{ editingHub ? 'Tutup Form Edit' : 'Edit Konfigurasi' }}</span>
                        </button>
                    </div>
                </div>

                <!-- Summary View of Hub + WireGuard Public Keys -->
                <div v-if="hub && !editingHub" class="p-5 space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-3">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Host &amp; API CHR</p>
                            <p class="mt-1 text-xs font-bold font-mono text-[#1B1642] dark:text-white truncate">
                                {{ hub.public_host }}:{{ hub.api_port }}
                            </p>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">User: {{ hub.api_username }}</p>
                        </div>

                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-3">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Tunnel VM → CHR</p>
                            <p class="mt-1 text-xs font-bold uppercase text-[#1B1642] dark:text-white">{{ hub.vm_protocol }}</p>
                            <p class="text-[11px] font-mono text-slate-500 dark:text-slate-400 mt-0.5">
                                {{ hub.wg_interface }} · UDP {{ hub.wg_port }}
                            </p>
                        </div>

                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-3">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Subnet &amp; Gateway</p>
                            <p class="mt-1 text-xs font-bold font-mono text-[#1B1642] dark:text-white">{{ hub.subnet }}</p>
                            <p class="text-[11px] font-mono text-slate-500 dark:text-slate-400 mt-0.5">
                                CHR {{ hub.hub_vpn_ip }} · VM {{ hub.server_vpn_ip }}
                            </p>
                        </div>

                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-3">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">PPP Profile Khusus</p>
                            <p class="mt-1 text-xs font-bold font-mono text-[#1B1642] dark:text-white truncate">{{ hub.ppp_profile }}</p>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">IP berikutnya: {{ nextVpnIp }}</p>
                        </div>
                    </div>

                    <div v-if="hub.chr_wg_public_key || hub.server_wg_public_key" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-2.5 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
                                    <KeyRound class="w-3 h-3 text-emerald-500" /> CHR WireGuard Public Key
                                </p>
                                <p class="font-mono text-[11px] text-slate-700 dark:text-slate-200 truncate mt-0.5">
                                    {{ hub.chr_wg_public_key || 'Belum sync ke CHR' }}
                                </p>
                            </div>
                            <button
                                v-if="hub.chr_wg_public_key"
                                type="button"
                                @click="copyText(hub.chr_wg_public_key, 'chr-pub')"
                                class="p-1.5 rounded-lg hover:bg-slate-200/70 dark:hover:bg-slate-700 text-slate-500 cursor-pointer shrink-0"
                                title="Salin Public Key CHR"
                            >
                                <Check v-if="copiedKey === 'chr-pub'" class="w-3.5 h-3.5 text-emerald-500" />
                                <Copy v-else class="w-3.5 h-3.5" />
                            </button>
                        </div>

                        <div class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60 px-3.5 py-2.5 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
                                    <KeyRound class="w-3 h-3 text-[#562FD6]" /> VM RadiusOps WireGuard Public Key
                                </p>
                                <p class="font-mono text-[11px] text-slate-700 dark:text-slate-200 truncate mt-0.5">
                                    {{ hub.server_wg_public_key || '-' }}
                                </p>
                            </div>
                            <button
                                v-if="hub.server_wg_public_key"
                                type="button"
                                @click="copyText(hub.server_wg_public_key, 'vm-pub')"
                                class="p-1.5 rounded-lg hover:bg-slate-200/70 dark:hover:bg-slate-700 text-slate-500 cursor-pointer shrink-0"
                                title="Salin Public Key VM"
                            >
                                <Check v-if="copiedKey === 'vm-pub'" class="w-3.5 h-3.5 text-emerald-500" />
                                <Copy v-else class="w-3.5 h-3.5" />
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Edit Hub Form -->
                <form v-else class="p-5 space-y-4" @submit.prevent="saveHub">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nama VPN Hub *</label>
                            <input v-model="hubForm.name" type="text" required placeholder="CHR VPN Hub" :class="inputClass" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Publik / Domain CHR *</label>
                            <input v-model="hubForm.public_host" type="text" required placeholder="vpn.domainanda.id" :class="[inputClass, 'font-mono']" />
                            <p v-if="hubForm.errors.public_host" class="text-[11px] text-rose-500 mt-1">{{ hubForm.errors.public_host }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Protokol Tunnel VM → CHR *</label>
                            <AppSelect v-model="hubForm.vm_protocol" :options="vmProtocolOptions" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port API CHR *</label>
                            <input v-model.number="hubForm.api_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username API CHR *</label>
                            <input v-model="hubForm.api_username" type="text" required :class="[inputClass, 'font-mono']" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Password API CHR</label>
                            <div class="relative">
                                <input
                                    v-model="hubForm.api_password"
                                    :type="showHubApiPass ? 'text' : 'password'"
                                    :placeholder="hub?.has_api_password ? 'Kosongkan jika tetap' : 'Password API CHR'"
                                    :class="[inputClass, 'pr-9']"
                                />
                                <button
                                    type="button"
                                    @click="showHubApiPass = !showHubApiPass"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                >
                                    <EyeOff v-if="showHubApiPass" class="w-4 h-4" />
                                    <Eye v-else class="w-4 h-4" />
                                </button>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port WireGuard (UDP) *</label>
                            <input v-model.number="hubForm.wg_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                        </div>
                    </div>

                    <!-- Advanced Hub Settings -->
                    <div class="pt-1">
                        <button
                            type="button"
                            @click="showAdvancedHub = !showAdvancedHub"
                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#562FD6] dark:text-[#A78BFA] hover:underline cursor-pointer"
                        >
                            <ChevronDown class="w-3.5 h-3.5 transition-transform" :class="{ 'rotate-180': showAdvancedHub }" />
                            <span>Pengaturan Lanjutan (Subnet, IP Gateway, PPP Profile &amp; IPsec)</span>
                        </button>

                        <div v-if="showAdvancedHub" class="mt-3.5 space-y-3.5 p-4 rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427]/60">
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Subnet VPN *</label>
                                    <input v-model="hubForm.subnet" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Gateway CHR *</label>
                                    <input v-model="hubForm.hub_vpn_ip" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP VPN VM Server *</label>
                                    <input v-model="hubForm.server_vpn_ip" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">PPP Profile Khusus *</label>
                                    <input v-model="hubForm.ppp_profile" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Interface WireGuard CHR *</label>
                                    <input v-model="hubForm.wg_interface" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username PPP VM Server *</label>
                                    <input v-model="hubForm.server_ppp_username" type="text" required :class="[inputClass, 'font-mono']" />
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">L2TP IPsec Secret</label>
                                    <div class="relative">
                                        <input
                                            v-model="hubForm.l2tp_ipsec_secret"
                                            :type="showIpsecPass ? 'text' : 'password'"
                                            :placeholder="hub?.has_l2tp_ipsec_secret ? 'Kosongkan jika tetap' : 'Opsional (tanpa IPsec)'"
                                            :class="[inputClass, 'pr-9']"
                                        />
                                        <button
                                            type="button"
                                            @click="showIpsecPass = !showIpsecPass"
                                            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                        >
                                            <EyeOff v-if="showIpsecPass" class="w-4 h-4" />
                                            <Eye v-else class="w-4 h-4" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-3 border-t border-slate-100 dark:border-slate-800/80">
                        <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer select-none">
                            <input
                                v-model="hubForm.sync_chr"
                                type="checkbox"
                                class="w-4 h-4 rounded border-slate-300 text-[#562FD6] focus:ring-[#562FD6]/30"
                            />
                            <span>Sekalian setup otomatis WireGuard &amp; L2TP/SSTP di MikroTik CHR via API</span>
                        </label>

                        <div class="flex items-center justify-end gap-2">
                            <button
                                v-if="hub"
                                type="button"
                                @click="editingHub = false"
                                class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                :disabled="hubForm.processing"
                                class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-60 cursor-pointer"
                            >
                                <Loader2 v-if="hubForm.processing" class="w-4 h-4 animate-spin" />
                                <Save v-else class="w-4 h-4" />
                                <span>Simpan &amp; Konfigurasi Hub</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Main Professional Management Workspace Card -->
            <div class="rounded-3xl bg-white dark:bg-[#13182E] border border-slate-200/80 dark:border-slate-800/80 shadow-sm overflow-hidden">
                <!-- Unified Toolbar: Segmented Tabs + Search + Contextual Primary Button -->
                <div class="px-5 py-4 border-b border-slate-100 dark:border-slate-800/80 flex flex-col xl:flex-row xl:items-center justify-between gap-3.5">
                    <!-- Segmented Tabs -->
                    <div class="inline-flex flex-wrap items-center gap-1 p-1 rounded-2xl bg-slate-100/90 dark:bg-[#0d1224] border border-slate-200/70 dark:border-slate-800">
                        <button
                            type="button"
                            @click="activeTab = 'radius'"
                            :class="[
                                'px-3.5 py-2 rounded-xl text-xs font-bold inline-flex items-center gap-2 transition-all cursor-pointer',
                                activeTab === 'radius'
                                    ? 'bg-white dark:bg-[#1a2240] text-[#562FD6] dark:text-[#A78BFA] shadow-sm'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200',
                            ]"
                        >
                            <Wifi class="w-3.5 h-3.5" />
                            <span>Router Cabang</span>
                            <span
                                class="px-1.5 py-0.5 rounded-md text-[10px] font-extrabold"
                                :class="activeTab === 'radius' ? 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]' : 'bg-slate-200/70 dark:bg-slate-800 text-slate-500'"
                            >
                                {{ peers.length }}
                            </span>
                        </button>

                        <button
                            type="button"
                            @click="activeTab = 'remote'"
                            :class="[
                                'px-3.5 py-2 rounded-xl text-xs font-bold inline-flex items-center gap-2 transition-all cursor-pointer',
                                activeTab === 'remote'
                                    ? 'bg-white dark:bg-[#1a2240] text-[#562FD6] dark:text-[#A78BFA] shadow-sm'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200',
                            ]"
                        >
                            <Monitor class="w-3.5 h-3.5" />
                            <span>VPN Remote</span>
                            <span
                                class="px-1.5 py-0.5 rounded-md text-[10px] font-extrabold"
                                :class="activeTab === 'remote' ? 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]' : 'bg-slate-200/70 dark:bg-slate-800 text-slate-500'"
                            >
                                {{ remotePeers.length }}
                            </span>
                        </button>

                        <button
                            type="button"
                            @click="activeTab = 'ports'"
                            :class="[
                                'px-3.5 py-2 rounded-xl text-xs font-bold inline-flex items-center gap-2 transition-all cursor-pointer',
                                activeTab === 'ports'
                                    ? 'bg-white dark:bg-[#1a2240] text-[#562FD6] dark:text-[#A78BFA] shadow-sm'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200',
                            ]"
                        >
                            <Share2 class="w-3.5 h-3.5" />
                            <span>Remote Ports</span>
                            <span
                                class="px-1.5 py-0.5 rounded-md text-[10px] font-extrabold"
                                :class="activeTab === 'ports' ? 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]' : 'bg-slate-200/70 dark:bg-slate-800 text-slate-500'"
                            >
                                {{ portForwards.length }}
                            </span>
                        </button>
                    </div>

                    <!-- Search & Primary CTA -->
                    <div class="flex flex-col sm:flex-row sm:items-center gap-2.5">
                        <div class="relative flex-1 sm:w-64">
                            <Search class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                v-model="currentSearch"
                                type="text"
                                :placeholder="activeTab === 'ports' ? 'Cari layanan, peer, port...' : 'Cari router, IP VPN, protokol...'"
                                class="w-full h-9 pl-9 pr-3.5 rounded-xl border border-slate-200 dark:border-slate-700/80 bg-slate-50/80 dark:bg-[#0e1427] text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#562FD6]/30 focus:bg-white dark:focus:bg-[#0e1427] transition-all"
                            />
                        </div>

                        <button
                            v-if="activeTab === 'radius'"
                            type="button"
                            :disabled="!hub"
                            @click="openPeerModal"
                            class="h-9 px-4 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center justify-center gap-1.5 shadow-sm shadow-[#562FD6]/25 disabled:opacity-50 transition-all cursor-pointer shrink-0"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Tambah Router Cabang</span>
                        </button>

                        <button
                            v-else-if="activeTab === 'remote'"
                            type="button"
                            :disabled="!hub"
                            @click="openRemoteModal"
                            class="h-9 px-4 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center justify-center gap-1.5 shadow-sm shadow-[#562FD6]/25 disabled:opacity-50 transition-all cursor-pointer shrink-0"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Buat Akun VPN Remote</span>
                        </button>

                        <button
                            v-else
                            type="button"
                            :disabled="!hub || (peers.length === 0 && remotePeers.length === 0)"
                            @click="openPortModal()"
                            class="h-9 px-4 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center justify-center gap-1.5 shadow-sm shadow-[#562FD6]/25 disabled:opacity-50 transition-all cursor-pointer shrink-0"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Tambah Port DST-NAT</span>
                        </button>
                    </div>
                </div>

                <!-- TAB 1: ROUTER CABANG RADIUS -->
                <div v-if="activeTab === 'radius'">
                    <div v-if="filteredRadiusPeers.length === 0" class="px-6 py-14 text-center">
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 dark:bg-slate-800/80 text-slate-400 flex items-center justify-center mx-auto mb-3">
                            <Wifi class="w-5 h-5" />
                        </div>
                        <p class="text-sm font-bold text-slate-700 dark:text-slate-200">
                            {{ searchRadius ? 'Router cabang tidak ditemukan' : 'Belum ada router cabang RADIUS' }}
                        </p>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-md mx-auto">
                            {{ searchRadius ? 'Coba kata kunci pencarian lain.' : 'Tambahkan router cabang untuk mendapatkan IP VPN otomatis, port DST-NAT acak di CHR, dan script 1× copy-paste.' }}
                        </p>
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-slate-50/90 dark:bg-[#0d1224]/70 border-b border-slate-100 dark:border-slate-800/80 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                    <th class="px-5 py-3">Router Cabang</th>
                                    <th class="px-4 py-3">Protokol &amp; IP VPN</th>
                                    <th class="px-4 py-3">Remote DST-NAT (CHR)</th>
                                    <th class="px-4 py-3">Layanan &amp; Secret</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70 text-xs">
                                <tr
                                    v-for="peer in paginatedRadiusPeers"
                                    :key="peer.id"
                                    class="hover:bg-slate-50/70 dark:hover:bg-slate-800/25 transition-colors"
                                >
                                    <td class="px-5 py-3.5 align-middle">
                                        <p class="font-bold text-[#1B1642] dark:text-white">{{ peer.name }}</p>
                                        <p v-if="peer.notes" class="text-[11px] text-slate-400 truncate max-w-[200px] mt-0.5">{{ peer.notes }}</p>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase border"
                                                :class="protocolBadgeClass(peer.protocol)"
                                            >
                                                {{ peer.protocol }}
                                            </span>
                                            <span class="font-mono font-bold text-slate-700 dark:text-slate-200">{{ peer.vpn_ip }}</span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <button
                                                v-if="peer.nat_api_enabled && peer.nat_api_port && hub?.public_host"
                                                type="button"
                                                @click="copyText(`${hub.public_host}:${peer.nat_api_port}`, `nat-${peer.id}`)"
                                                class="inline-flex items-center gap-1.5 px-2 py-1 rounded-lg bg-[#562FD6]/10 hover:bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] font-mono text-[11px] font-bold transition-colors cursor-pointer"
                                                :title="`API: ${hub.public_host}:${peer.nat_api_port} → ${peer.vpn_ip}:${peer.api_port}`"
                                            >
                                                <span>API :{{ peer.nat_api_port }}</span>
                                                <Check v-if="copiedKey === `nat-${peer.id}`" class="w-3 h-3 text-emerald-500" />
                                                <Copy v-else class="w-3 h-3 opacity-70" />
                                            </button>

                                            <button
                                                v-for="pf in peer.port_forwards"
                                                :key="pf.id"
                                                type="button"
                                                @click="copyText(`${hub?.public_host}:${pf.public_port}`, `pf-${pf.id}`)"
                                                :class="[
                                                    'inline-flex items-center gap-1 px-2 py-1 rounded-lg font-mono text-[11px] font-bold border transition-colors cursor-pointer',
                                                    pf.is_active
                                                        ? presetBadgeClass(pf.service_preset)
                                                        : 'bg-slate-100 dark:bg-slate-800 text-slate-400 border-slate-200 dark:border-slate-700 line-through',
                                                ]"
                                                :title="`${pf.label}: ${hub?.public_host}:${pf.public_port} → ${pf.target_ip}:${pf.target_port}`"
                                            >
                                                <span>{{ pf.label }} :{{ pf.public_port }}</span>
                                                <Check v-if="copiedKey === `pf-${pf.id}`" class="w-3 h-3 text-emerald-500" />
                                                <Copy v-else class="w-2.5 h-2.5 opacity-60" />
                                            </button>

                                            <button
                                                type="button"
                                                @click="openPortModal(peer)"
                                                class="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-dashed border-slate-300 dark:border-slate-700 hover:border-[#562FD6] text-slate-500 hover:text-[#562FD6] dark:hover:text-[#A78BFA] text-[10px] font-bold transition-colors cursor-pointer"
                                                title="Tambah DST-NAT Winbox / WebFig / SSH untuk router ini"
                                            >
                                                <Plus class="w-3 h-3" />
                                                <span>Port</span>
                                            </button>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <p class="text-[11px] font-bold uppercase text-slate-700 dark:text-slate-200">{{ peer.service_type }}</p>
                                        <button
                                            type="button"
                                            @click="copyText(peer.radius_secret, `sec-${peer.id}`)"
                                            class="inline-flex items-center gap-1 font-mono text-[11px] text-slate-400 hover:text-[#562FD6] cursor-pointer mt-0.5"
                                            title="Salin RADIUS Secret"
                                        >
                                            <span>{{ peer.radius_secret }}</span>
                                            <Check v-if="copiedKey === `sec-${peer.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-2.5 h-2.5 opacity-60" />
                                        </button>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="peer.synced_to_chr
                                                    ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                    : 'bg-amber-500/10 text-amber-700 dark:text-amber-300'"
                                            >
                                                {{ peer.synced_to_chr ? 'CHR OK' : 'Belum Sync' }}
                                            </span>
                                            <span
                                                v-if="peer.in_nas"
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]"
                                            >
                                                NAS Aktif
                                            </span>
                                            <span
                                                v-if="peer.in_nas"
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="peer.profiles_synced
                                                    ? 'bg-cyan-500/10 text-cyan-700 dark:text-cyan-300'
                                                    : 'bg-slate-200/80 dark:bg-slate-800 text-slate-500 dark:text-slate-400'"
                                                :title="peer.profiles_synced ? 'Profil sistem RadiusOps sudah ter-push ke MikroTik' : 'Menunggu VPN aktif untuk auto-push profil'"
                                            >
                                                {{ peer.profiles_synced ? 'Profil OK' : 'Menunggu VPN' }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-5 py-3.5 align-middle whitespace-nowrap text-right">
                                        <div class="inline-flex items-center justify-end gap-1.5">
                                            <button
                                                type="button"
                                                @click="openScriptModal(peer)"
                                                class="h-8 px-2.5 rounded-lg bg-[#562FD6]/10 hover:bg-[#562FD6]/20 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-bold inline-flex items-center gap-1 transition-colors cursor-pointer"
                                                title="Lihat Script 1× Copy-Paste MikroTik"
                                            >
                                                <Code2 class="w-3.5 h-3.5" />
                                                <span>Script</span>
                                            </button>
                                            <button
                                                type="button"
                                                @click="openEditPeerModal(peer)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Edit Router Cabang"
                                            >
                                                <Pencil class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="syncPeer(peer)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Sync ke CHR & Push Profil"
                                            >
                                                <RefreshCw class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="deletePeer(peer)"
                                                :class="peer.in_nas
                                                    ? 'w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-800 text-slate-300 dark:text-slate-600 cursor-not-allowed inline-flex items-center justify-center'
                                                    : 'w-8 h-8 rounded-lg border border-rose-200 dark:border-rose-500/30 hover:bg-rose-50 dark:hover:bg-rose-500/15 text-rose-600 dark:text-rose-400 inline-flex items-center justify-center transition-colors cursor-pointer'"
                                                :title="peer.in_nas ? 'Hapus dulu di menu Router & NAS sebelum menghapus tunnel' : 'Hapus Tunnel VPN'"
                                            >
                                                <Trash2 class="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :total="filteredRadiusPeers.length"
                        :page="radiusPage"
                        :per-page="radiusPerPage"
                        @update:page="radiusPage = $event"
                        @update:per-page="radiusPerPage = $event"
                    />
                </div>

                <!-- TAB 2: VPN REMOTE MANDIRI -->
                <div v-else-if="activeTab === 'remote'">
                    <div v-if="filteredRemotePeers.length === 0" class="px-6 py-14 text-center">
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 dark:bg-slate-800/80 text-slate-400 flex items-center justify-center mx-auto mb-3">
                            <Monitor class="w-5 h-5" />
                        </div>
                        <p class="text-sm font-bold text-slate-700 dark:text-slate-200">
                            {{ searchRemote ? 'Akun VPN Remote tidak ditemukan' : 'Belum ada akun VPN Remote Mandiri' }}
                        </p>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-md mx-auto">
                            {{ searchRemote ? 'Coba kata kunci pencarian lain.' : 'Buat akun VPN non-RADIUS untuk remote Winbox, WebFig, SSH, atau OLT dengan IP VPN & port publik CHR acak otomatis.' }}
                        </p>
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-slate-50/90 dark:bg-[#0d1224]/70 border-b border-slate-100 dark:border-slate-800/80 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                    <th class="px-5 py-3">Perangkat / Akun</th>
                                    <th class="px-4 py-3">Protokol &amp; IP VPN</th>
                                    <th class="px-4 py-3">Kredensial / Key</th>
                                    <th class="px-4 py-3">Remote Ports (CHR)</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70 text-xs">
                                <tr
                                    v-for="peer in paginatedRemotePeers"
                                    :key="peer.id"
                                    class="hover:bg-slate-50/70 dark:hover:bg-slate-800/25 transition-colors"
                                >
                                    <td class="px-5 py-3.5 align-middle">
                                        <p class="font-bold text-[#1B1642] dark:text-white">{{ peer.name }}</p>
                                        <p v-if="peer.notes" class="text-[11px] text-slate-400 truncate max-w-[200px] mt-0.5">{{ peer.notes }}</p>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase border"
                                                :class="protocolBadgeClass(peer.protocol)"
                                            >
                                                {{ peer.protocol }}
                                            </span>
                                            <span class="font-mono font-bold text-slate-700 dark:text-slate-200">{{ peer.vpn_ip }}</span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle">
                                        <div v-if="peer.protocol === 'wireguard'" class="font-mono text-[11px] text-slate-500 dark:text-slate-400 truncate max-w-[170px]" :title="peer.wg_public_key">
                                            WG: {{ peer.wg_public_key?.slice(0, 18) }}…
                                        </div>
                                        <button
                                            v-else
                                            type="button"
                                            @click="copyText(peer.ppp_username, `pppu-${peer.id}`)"
                                            class="inline-flex items-center gap-1 font-mono text-[11px] text-slate-600 dark:text-slate-300 hover:text-[#562FD6] cursor-pointer"
                                            title="Salin Username PPP"
                                        >
                                            <span>{{ peer.ppp_username }}</span>
                                            <Check v-if="copiedKey === `pppu-${peer.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-2.5 h-2.5 opacity-60" />
                                        </button>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <button
                                                v-for="pf in peer.port_forwards"
                                                :key="pf.id"
                                                type="button"
                                                @click="copyText(`${hub?.public_host}:${pf.public_port}`, `rpf-${pf.id}`)"
                                                :class="[
                                                    'inline-flex items-center gap-1 px-2 py-1 rounded-lg font-mono text-[11px] font-bold border transition-colors cursor-pointer',
                                                    pf.is_active
                                                        ? presetBadgeClass(pf.service_preset)
                                                        : 'bg-slate-100 dark:bg-slate-800 text-slate-400 border-slate-200 dark:border-slate-700 line-through',
                                                ]"
                                                :title="`${pf.label}: ${hub?.public_host}:${pf.public_port} → ${pf.target_ip}:${pf.target_port}`"
                                            >
                                                <span>{{ pf.label }} :{{ pf.public_port }}</span>
                                                <Check v-if="copiedKey === `rpf-${pf.id}`" class="w-3 h-3 text-emerald-500" />
                                                <Copy v-else class="w-2.5 h-2.5 opacity-60" />
                                            </button>

                                            <button
                                                type="button"
                                                @click="openPortModal(peer)"
                                                class="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-dashed border-slate-300 dark:border-slate-700 hover:border-[#562FD6] text-slate-500 hover:text-[#562FD6] dark:hover:text-[#A78BFA] text-[10px] font-bold transition-colors cursor-pointer"
                                                title="Tambah Port DST-NAT"
                                            >
                                                <Plus class="w-3 h-3" />
                                                <span>Port</span>
                                            </button>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="peer.is_active
                                                    ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                    : 'bg-slate-200 dark:bg-slate-700 text-slate-500 dark:text-slate-300'"
                                            >
                                                {{ peer.is_active ? 'Aktif' : 'Nonaktif' }}
                                            </span>
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="peer.synced_to_chr
                                                    ? 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]'
                                                    : 'bg-amber-500/10 text-amber-700 dark:text-amber-300'"
                                            >
                                                {{ peer.synced_to_chr ? 'CHR OK' : 'Belum Sync' }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-5 py-3.5 align-middle whitespace-nowrap text-right">
                                        <div class="inline-flex items-center justify-end gap-1.5">
                                            <button
                                                type="button"
                                                @click="openScriptModal(peer)"
                                                class="h-8 px-2.5 rounded-lg bg-[#562FD6]/10 hover:bg-[#562FD6]/20 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-bold inline-flex items-center gap-1 transition-colors cursor-pointer"
                                                title="Script VPN Client MikroTik"
                                            >
                                                <Code2 class="w-3.5 h-3.5" />
                                                <span>Script</span>
                                            </button>
                                            <button
                                                type="button"
                                                @click="openEditRemoteModal(peer)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Edit Akun VPN Remote"
                                            >
                                                <Pencil class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="togglePeer(peer)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                :class="peer.is_active ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400'"
                                                :title="peer.is_active ? 'Nonaktifkan VPN di CHR' : 'Aktifkan VPN di CHR'"
                                            >
                                                <Power class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="syncPeer(peer)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Sync ulang ke CHR"
                                            >
                                                <RefreshCw class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="deletePeer(peer)"
                                                class="w-8 h-8 rounded-lg border border-rose-200 dark:border-rose-500/30 hover:bg-rose-50 dark:hover:bg-rose-500/15 text-rose-600 dark:text-rose-400 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Hapus Akun VPN & DST-NAT"
                                            >
                                                <Trash2 class="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :total="filteredRemotePeers.length"
                        :page="remotePage"
                        :per-page="remotePerPage"
                        @update:page="remotePage = $event"
                        @update:per-page="remotePerPage = $event"
                    />
                </div>

                <!-- TAB 3: REMOTE PORTS / DST-NAT -->
                <div v-else>
                    <div v-if="filteredPortForwards.length === 0" class="px-6 py-14 text-center">
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 dark:bg-slate-800/80 text-slate-400 flex items-center justify-center mx-auto mb-3">
                            <Share2 class="w-5 h-5" />
                        </div>
                        <p class="text-sm font-bold text-slate-700 dark:text-slate-200">
                            {{ searchPorts ? 'Rule DST-NAT tidak ditemukan' : 'Belum ada rule Remote Port / DST-NAT' }}
                        </p>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-md mx-auto">
                            {{ searchPorts ? 'Coba kata kunci pencarian lain.' : 'Tambahkan port forwarding Winbox (8291), WebFig (80), SSH (22), API, atau Custom — port publik CHR dibuat acak otomatis.' }}
                        </p>
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-slate-50/90 dark:bg-[#0d1224]/70 border-b border-slate-100 dark:border-slate-800/80 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                    <th class="px-5 py-3">Layanan</th>
                                    <th class="px-4 py-3">Perangkat / Peer</th>
                                    <th class="px-4 py-3">Alamat Publik (CHR)</th>
                                    <th class="px-4 py-3">Target Internal</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70 text-xs">
                                <tr
                                    v-for="pf in paginatedPortForwards"
                                    :key="pf.id"
                                    class="hover:bg-slate-50/70 dark:hover:bg-slate-800/25 transition-colors"
                                >
                                    <td class="px-5 py-3.5 align-middle">
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase border"
                                                :class="presetBadgeClass(pf.service_preset)"
                                            >
                                                {{ pf.service_preset }}
                                            </span>
                                            <span class="font-bold text-[#1B1642] dark:text-white">{{ pf.label }}</span>
                                        </div>
                                        <p v-if="pf.notes" class="text-[11px] text-slate-400 mt-0.5 truncate max-w-[200px]">{{ pf.notes }}</p>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-semibold text-slate-700 dark:text-slate-200">{{ pf.peer_name }}</span>
                                            <span
                                                class="px-1.5 py-0.5 rounded text-[9px] font-bold uppercase"
                                                :class="pf.peer_purpose === 'remote'
                                                    ? 'bg-cyan-500/10 text-cyan-700 dark:text-cyan-300'
                                                    : 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]'"
                                            >
                                                {{ pf.peer_purpose === 'remote' ? 'Remote' : 'RADIUS' }}
                                            </span>
                                        </div>
                                        <p class="font-mono text-[11px] text-slate-400 mt-0.5">{{ pf.peer_vpn_ip }}</p>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <button
                                            type="button"
                                            @click="copyText(`${hub?.public_host}:${pf.public_port}`, `pft-${pf.id}`)"
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-[#562FD6]/10 hover:bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] font-mono text-[11px] font-bold transition-colors cursor-pointer"
                                            title="Salin alamat publik untuk Winbox / Browser / SSH"
                                        >
                                            <span>{{ hub?.public_host }}:{{ pf.public_port }}</span>
                                            <Check v-if="copiedKey === `pft-${pf.id}`" class="w-3 h-3 text-emerald-500" />
                                            <Copy v-else class="w-3 h-3 opacity-70" />
                                        </button>
                                        <span class="ml-1.5 text-[10px] font-bold uppercase text-slate-400">{{ pf.protocol }}</span>
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap font-mono text-[11px] text-slate-600 dark:text-slate-300">
                                        {{ pf.target_ip }}:{{ pf.target_port }}
                                    </td>
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-1.5">
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="pf.is_active
                                                    ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                    : 'bg-slate-200 dark:bg-slate-700 text-slate-500 dark:text-slate-300'"
                                            >
                                                {{ pf.is_active ? 'Aktif' : 'Nonaktif' }}
                                            </span>
                                            <span
                                                class="px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                :class="pf.synced_to_chr
                                                    ? 'bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]'
                                                    : 'bg-amber-500/10 text-amber-700 dark:text-amber-300'"
                                            >
                                                {{ pf.synced_to_chr ? 'CHR OK' : 'Pending' }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-5 py-3.5 align-middle whitespace-nowrap text-right">
                                        <div class="inline-flex items-center justify-end gap-1.5">
                                            <button
                                                type="button"
                                                @click="openEditPortModal(pf)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Edit Rule DST-NAT"
                                            >
                                                <Pencil class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="togglePortForward(pf)"
                                                class="w-8 h-8 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                :class="pf.is_active ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400'"
                                                :title="pf.is_active ? 'Nonaktifkan rule di CHR' : 'Aktifkan rule di CHR'"
                                            >
                                                <Power class="w-3.5 h-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="deletePortForward(pf)"
                                                class="w-8 h-8 rounded-lg border border-rose-200 dark:border-rose-500/30 hover:bg-rose-50 dark:hover:bg-rose-500/15 text-rose-600 dark:text-rose-400 inline-flex items-center justify-center transition-colors cursor-pointer"
                                                title="Hapus rule DST-NAT dari CHR"
                                            >
                                                <Trash2 class="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :total="filteredPortForwards.length"
                        :page="portsPage"
                        :per-page="portsPerPage"
                        @update:page="portsPage = $event"
                        @update:per-page="portsPerPage = $event"
                    />
                </div>
            </div>
        </div>

        <!-- MODAL 1: TAMBAH / EDIT ROUTER CABANG RADIUS -->
        <AppModal
            :show="showPeerModal"
            max-width="2xl"
            :title="editingPeer ? 'Edit Router MikroTik Cabang' : 'Tambah Router MikroTik Cabang'"
            :subtitle="editingPeer ? 'Perbarui pengaturan router; IP VPN & protokol tetap dikunci oleh sistem' : 'IP VPN & port DST-NAT CHR dialokasikan otomatis oleh sistem untuk mencegah bentrok'"
            icon-bg="bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]"
            @close="showPeerModal = false; editingPeer = null"
        >
            <template #icon>
                <Wifi class="w-5 h-5" />
            </template>

            <form id="vpn-peer-form" class="space-y-4" @submit.prevent="submitPeer">
                <!-- Auto-Allocated System Banner -->
                <div class="rounded-2xl border border-[#562FD6]/20 bg-[#562FD6]/5 dark:bg-[#562FD6]/10 px-4 py-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-xl bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center shrink-0">
                            <Lock class="w-4 h-4" />
                        </div>
                        <div class="min-w-0">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                {{ editingPeer ? 'IP VPN & Protokol (Terkunci)' : 'IP VPN Statis (Otomatis)' }}
                            </p>
                            <p class="text-xs font-extrabold font-mono text-[#1B1642] dark:text-white">
                                {{ editingPeer ? `${editingPeer.vpn_ip} · ${editingPeer.protocol.toUpperCase()}` : nextVpnIp }}
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                            <Shuffle class="w-4 h-4" />
                        </div>
                        <div class="min-w-0">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Port Publik DST-NAT CHR</p>
                            <p class="text-xs font-extrabold text-[#1B1642] dark:text-white font-mono">
                                <template v-if="editingPeer && editingPeer.nat_api_port">
                                    {{ hub?.public_host }}:{{ editingPeer.nat_api_port }}
                                </template>
                                <template v-else>
                                    Acak Sistem (20000–59999)
                                </template>
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Section 1: Identitas & Protokol -->
                <div :class="sectionCardClass">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-extrabold flex items-center justify-center">1</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Identitas &amp; Layanan RADIUS</span>
                        </div>
                        <span class="text-[11px] text-slate-400">FreeRADIUS Client</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Nama Router Cabang <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="peerForm.name"
                                type="text"
                                required
                                placeholder="Contoh: MikroTik-Cabang-Selatan"
                                :class="inputClass"
                            />
                            <p v-if="peerForm.errors.name" class="text-[11px] text-rose-500 mt-1">{{ peerForm.errors.name }}</p>
                        </div>

                        <div v-if="!editingPeer">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Protokol VPN <span class="text-rose-500">*</span>
                            </label>
                            <AppSelect v-model="peerForm.protocol" :options="peerProtocolOptions" />
                        </div>

                        <div v-else>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                CoA Port <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model.number="peerForm.coa_port"
                                type="number"
                                min="1"
                                max="65535"
                                required
                                :class="[inputClass, 'font-mono']"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Layanan RADIUS <span class="text-rose-500">*</span>
                            </label>
                            <AppSelect v-model="peerForm.service_type" :options="serviceTypeOptions" />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                RADIUS Secret <span class="text-slate-400 font-normal">({{ editingPeer ? 'kosongkan jika tetap' : 'opsional' }})</span>
                            </label>
                            <input
                                v-model="peerForm.radius_secret"
                                type="text"
                                :placeholder="editingPeer ? 'Kosongkan jika tetap' : 'Otomatis acak jika kosong'"
                                :class="[inputClass, 'font-mono']"
                            />
                        </div>
                    </div>
                </div>

                <!-- Section 2: Koneksi MikroTik API Cabang -->
                <div :class="sectionCardClass">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-[11px] font-extrabold flex items-center justify-center">2</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Koneksi MikroTik API Cabang</span>
                        </div>
                        <span class="text-[11px] text-slate-400">Sync Profil &amp; Auto-Cleanup</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Username API</label>
                            <input v-model="peerForm.api_username" type="text" placeholder="admin" :class="[inputClass, 'font-mono']" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Password API</label>
                            <div class="relative">
                                <input
                                    v-model="peerForm.api_password"
                                    :type="showPeerApiPass ? 'text' : 'password'"
                                    :placeholder="editingPeer?.has_api_password ? 'Kosongkan jika tetap' : 'Opsional'"
                                    :class="[inputClass, 'pr-9']"
                                />
                                <button
                                    type="button"
                                    @click="showPeerApiPass = !showPeerApiPass"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                >
                                    <EyeOff v-if="showPeerApiPass" class="w-4 h-4" />
                                    <Eye v-else class="w-4 h-4" />
                                </button>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Port API Internal</label>
                            <input v-model.number="peerForm.api_port" type="number" min="1" max="65535" :class="[inputClass, 'font-mono']" />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Catatan <span class="text-slate-400 font-normal">(opsional)</span></label>
                        <input v-model="peerForm.notes" type="text" placeholder="Lokasi cabang, ISP, atau catatan perangkat" :class="inputClass" />
                    </div>
                </div>

                <!-- Section 3: Otomatisasi -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#0e1427]/60 p-4 space-y-2.5">
                    <label class="flex items-center gap-2.5 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                        <input
                            v-model="peerForm.nat_api_enabled"
                            type="checkbox"
                            class="w-4 h-4 rounded border-slate-300 text-[#562FD6] focus:ring-[#562FD6]/30"
                        />
                        <span>Aktifkan rule <strong>DST-NAT API</strong> (port publik acak) di MikroTik CHR</span>
                    </label>
                    <label class="flex items-center gap-2.5 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                        <input
                            v-model="peerForm.sync_chr"
                            type="checkbox"
                            class="w-4 h-4 rounded border-slate-300 text-[#562FD6] focus:ring-[#562FD6]/30"
                        />
                        <span>Push perubahan akun VPN &amp; DST-NAT langsung ke MikroTik CHR via API</span>
                    </label>
                    <label v-if="!editingPeer" class="flex items-center gap-2.5 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                        <input
                            v-model="peerForm.register_nas"
                            type="checkbox"
                            class="w-4 h-4 rounded border-slate-300 text-[#562FD6] focus:ring-[#562FD6]/30"
                        />
                        <span>Daftarkan otomatis ke menu <strong>Router &amp; NAS</strong> + tabel FreeRADIUS</span>
                    </label>
                </div>
            </form>

            <template #footer>
                <div class="flex items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showPeerModal = false; editingPeer = null"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="vpn-peer-form"
                        :disabled="peerForm.processing"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-60 cursor-pointer"
                    >
                        <Loader2 v-if="peerForm.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else-if="editingPeer" class="w-4 h-4" />
                        <Plus v-else class="w-4 h-4" />
                        <span>{{ editingPeer ? 'Simpan Perubahan' : 'Simpan & Buat Peer' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- MODAL 2: BUAT / EDIT AKUN VPN REMOTE MANDIRI -->
        <AppModal
            :show="showRemoteModal"
            max-width="2xl"
            :title="editingRemotePeer ? 'Edit Akun VPN Remote Mandiri' : 'Buat Akun VPN Remote Mandiri'"
            :subtitle="editingRemotePeer ? 'Perbarui nama, kredensial PPP, atau catatan; IP VPN tetap dikunci sistem' : 'Akun VPN khusus remote Winbox / WebFig / SSH / OLT tanpa terdaftar ke FreeRADIUS'"
            icon-bg="bg-cyan-500/10 text-cyan-600 dark:text-cyan-400"
            @close="showRemoteModal = false; editingRemotePeer = null"
        >
            <template #icon>
                <Monitor class="w-5 h-5" />
            </template>

            <form id="vpn-remote-form" class="space-y-4" @submit.prevent="submitRemotePeer">
                <!-- Auto-Allocated System Banner -->
                <div class="rounded-2xl border border-cyan-500/20 bg-cyan-500/5 dark:bg-cyan-500/10 px-4 py-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-xl bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 flex items-center justify-center shrink-0">
                            <Lock class="w-4 h-4" />
                        </div>
                        <div>
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                {{ editingRemotePeer ? 'IP VPN & Protokol (Terkunci)' : 'IP VPN Statis (Otomatis)' }}
                            </p>
                            <p class="text-xs font-extrabold font-mono text-[#1B1642] dark:text-white">
                                {{ editingRemotePeer ? `${editingRemotePeer.vpn_ip} · ${editingRemotePeer.protocol.toUpperCase()}` : nextVpnIp }}
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                            <Shuffle class="w-4 h-4" />
                        </div>
                        <div>
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Port Publik DST-NAT CHR</p>
                            <p class="text-xs font-extrabold text-[#1B1642] dark:text-white">
                                {{ editingRemotePeer ? 'Kelola port dari tab Remote Ports' : 'Acak Sistem (20000–59999)' }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Section 1: Identitas -->
                <div :class="sectionCardClass">
                    <div class="flex items-center gap-2">
                        <span class="w-5 h-5 rounded-md bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 text-[11px] font-extrabold flex items-center justify-center">1</span>
                        <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Identitas &amp; Kredensial</span>
                    </div>

                    <div :class="editingRemotePeer ? 'grid grid-cols-1 gap-3.5' : 'grid grid-cols-1 sm:grid-cols-2 gap-3.5'">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Nama Perangkat / Lokasi <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="remoteForm.name"
                                type="text"
                                required
                                placeholder="Contoh: Router-Gudang atau OLT-Utara"
                                :class="inputClass"
                            />
                            <p v-if="remoteForm.errors.name" class="text-[11px] text-rose-500 mt-1">{{ remoteForm.errors.name }}</p>
                        </div>

                        <div v-if="!editingRemotePeer">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Protokol VPN <span class="text-rose-500">*</span>
                            </label>
                            <AppSelect v-model="remoteForm.protocol" :options="peerProtocolOptions" />
                        </div>
                    </div>

                    <div v-if="remoteForm.protocol !== 'wireguard'" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Username PPP <span class="text-slate-400 font-normal">({{ editingRemotePeer ? 'opsional' : 'auto jika kosong' }})</span>
                            </label>
                            <input v-model="remoteForm.ppp_username" type="text" placeholder="Otomatis dibuat jika kosong" :class="[inputClass, 'font-mono']" />
                            <p v-if="remoteForm.errors.ppp_username" class="text-[11px] text-rose-500 mt-1">{{ remoteForm.errors.ppp_username }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Password PPP <span class="text-slate-400 font-normal">({{ editingRemotePeer ? 'kosongkan jika tetap' : 'auto jika kosong' }})</span>
                            </label>
                            <input
                                v-model="remoteForm.ppp_password"
                                type="text"
                                :placeholder="editingRemotePeer?.has_ppp_password ? 'Kosongkan jika tetap' : 'Otomatis acak jika kosong'"
                                :class="[inputClass, 'font-mono']"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Catatan <span class="text-slate-400 font-normal">(opsional)</span></label>
                        <input v-model="remoteForm.notes" type="text" placeholder="Keterangan lokasi atau perangkat" :class="inputClass" />
                    </div>
                </div>

                <!-- Section 2: Preset DST-NAT (Create Mode Only) -->
                <div v-if="!editingRemotePeer" :class="sectionCardClass">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-extrabold flex items-center justify-center">2</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Port Remote Otomatis (DST-NAT CHR)</span>
                        </div>
                        <span class="text-[11px] text-slate-400">Port publik acak</span>
                    </div>

                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                        <label
                            class="flex items-center gap-2 px-3 py-2.5 rounded-xl border transition-colors cursor-pointer"
                            :class="remoteForm.preset_winbox ? 'border-[#562FD6]/50 bg-[#562FD6]/10' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427]'"
                        >
                            <input v-model="remoteForm.preset_winbox" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                            <div>
                                <p class="text-xs font-bold text-[#1B1642] dark:text-white leading-tight">Winbox</p>
                                <p class="text-[10px] font-mono text-slate-400">Port 8291</p>
                            </div>
                        </label>

                        <label
                            class="flex items-center gap-2 px-3 py-2.5 rounded-xl border transition-colors cursor-pointer"
                            :class="remoteForm.preset_webfig ? 'border-[#562FD6]/50 bg-[#562FD6]/10' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427]'"
                        >
                            <input v-model="remoteForm.preset_webfig" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                            <div>
                                <p class="text-xs font-bold text-[#1B1642] dark:text-white leading-tight">WebFig</p>
                                <p class="text-[10px] font-mono text-slate-400">Port 80</p>
                            </div>
                        </label>

                        <label
                            class="flex items-center gap-2 px-3 py-2.5 rounded-xl border transition-colors cursor-pointer"
                            :class="remoteForm.preset_api ? 'border-[#562FD6]/50 bg-[#562FD6]/10' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427]'"
                        >
                            <input v-model="remoteForm.preset_api" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                            <div>
                                <p class="text-xs font-bold text-[#1B1642] dark:text-white leading-tight">API</p>
                                <p class="text-[10px] font-mono text-slate-400">Port 8728</p>
                            </div>
                        </label>

                        <label
                            class="flex items-center gap-2 px-3 py-2.5 rounded-xl border transition-colors cursor-pointer"
                            :class="remoteForm.preset_ssh ? 'border-[#562FD6]/50 bg-[#562FD6]/10' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427]'"
                        >
                            <input v-model="remoteForm.preset_ssh" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                            <div>
                                <p class="text-xs font-bold text-[#1B1642] dark:text-white leading-tight">SSH</p>
                                <p class="text-[10px] font-mono text-slate-400">Port 22</p>
                            </div>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-1">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Custom Label <span class="text-slate-400 font-normal">(opsional)</span>
                            </label>
                            <input v-model="remoteForm.custom_label" type="text" placeholder="Contoh: OLT-Web / CCTV" :class="inputClass" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Custom Target Port <span class="text-slate-400 font-normal">(opsional)</span>
                            </label>
                            <input v-model.number="remoteForm.custom_target_port" type="number" min="1" max="65535" placeholder="Contoh: 8080" :class="[inputClass, 'font-mono']" />
                        </div>
                    </div>
                </div>

                <label class="flex items-center gap-2.5 px-1 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                    <input v-model="remoteForm.sync_chr" type="checkbox" class="w-4 h-4 rounded border-slate-300 text-[#562FD6]" />
                    <span>{{ editingRemotePeer ? 'Push perubahan akun VPN langsung ke MikroTik CHR via API' : 'Push akun VPN & seluruh rule DST-NAT langsung ke MikroTik CHR via API' }}</span>
                </label>
            </form>

            <template #footer>
                <div class="flex items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showRemoteModal = false; editingRemotePeer = null"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="vpn-remote-form"
                        :disabled="remoteForm.processing"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-60 cursor-pointer"
                    >
                        <Loader2 v-if="remoteForm.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else-if="editingRemotePeer" class="w-4 h-4" />
                        <Plus v-else class="w-4 h-4" />
                        <span>{{ editingRemotePeer ? 'Simpan Perubahan' : 'Buat Akun VPN Remote' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- MODAL 3: TAMBAH / EDIT PORT FORWARDING / DST-NAT (CHR) -->
        <AppModal
            :show="showPortModal"
            max-width="xl"
            :title="editingPortForward ? 'Edit Port Forwarding (DST-NAT)' : 'Tambah Port Forwarding (DST-NAT)'"
            :subtitle="editingPortForward ? 'Perbarui layanan, protokol, atau target; Port Publik CHR tetap dikunci sistem' : 'Port publik CHR di-generate acak secara otomatis oleh sistem'"
            icon-bg="bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
            @close="showPortModal = false; editingPortForward = null"
        >
            <template #icon>
                <Share2 class="w-5 h-5" />
            </template>

            <form id="vpn-port-form" class="space-y-4" @submit.prevent="submitPortForward">
                <!-- Random / Locked Port Banner -->
                <div class="rounded-2xl border border-emerald-500/20 bg-emerald-500/5 dark:bg-emerald-500/10 px-4 py-3 flex items-center gap-3">
                    <div class="w-8 h-8 rounded-xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                        <Lock v-if="editingPortForward" class="w-4 h-4" />
                        <Shuffle v-else class="w-4 h-4" />
                    </div>
                    <div class="text-xs min-w-0">
                        <template v-if="editingPortForward">
                            <p class="font-bold text-[#1B1642] dark:text-white font-mono truncate">
                                {{ hub?.public_host }}:{{ editingPortForward.public_port }} ({{ editingPortForward.peer_name }})
                            </p>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Port publik CHR &amp; perangkat tujuan dikunci oleh sistem agar tetap unik.
                            </p>
                        </template>
                        <template v-else>
                            <p class="font-bold text-[#1B1642] dark:text-white">Port Publik CHR Otomatis &amp; Acak (20000–59999)</p>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Sistem memilih port unik bebas bentrok di <span class="font-mono">{{ hub?.public_host }}</span> untuk keamanan maksimal.
                            </p>
                        </template>
                    </div>
                </div>

                <!-- Quick Presets -->
                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-2">Pilih Preset Layanan</label>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="pr in pfPresets"
                            :key="pr.value"
                            type="button"
                            @click="selectPfPreset(pr.value)"
                            :class="[
                                'px-3 py-1.5 rounded-xl text-xs font-bold border transition-all cursor-pointer',
                                portForm.service_preset === pr.value
                                    ? 'bg-[#562FD6] text-white border-[#562FD6] shadow-sm shadow-[#562FD6]/25'
                                    : 'bg-white dark:bg-[#0e1427] text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-[#562FD6]/40',
                            ]"
                        >
                            {{ pr.label }}
                            <span v-if="pr.value !== 'custom'" class="opacity-75 font-mono ml-0.5">:{{ pr.targetPort }}</span>
                        </button>
                    </div>
                </div>

                <div :class="sectionCardClass">
                    <div v-if="!editingPortForward">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Perangkat / Peer VPN <span class="text-rose-500">*</span>
                        </label>
                        <AppSelect
                            v-model="portForm.vpn_peer_id"
                            :options="allPeerOptions"
                            placeholder="Pilih router / akun VPN"
                            @update:model-value="onPortPeerChange"
                        />
                        <p v-if="portForm.errors.vpn_peer_id" class="text-[11px] text-rose-500 mt-1">{{ portForm.errors.vpn_peer_id }}</p>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Label Layanan <span class="text-rose-500">*</span>
                            </label>
                            <input v-model="portForm.label" type="text" required placeholder="Contoh: Winbox Cabang" :class="inputClass" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Protokol <span class="text-rose-500">*</span>
                            </label>
                            <AppSelect v-model="portForm.protocol" :options="pfProtocolOptions" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Target Port Perangkat <span class="text-rose-500">*</span>
                            </label>
                            <input v-model.number="portForm.target_port" type="number" min="1" max="65535" required :class="[inputClass, 'font-mono']" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Target IP Internal <span class="text-slate-400 font-normal">(default IP VPN)</span>
                            </label>
                            <input v-model="portForm.target_ip" type="text" placeholder="Otomatis IP VPN peer" :class="[inputClass, 'font-mono']" />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Catatan <span class="text-slate-400 font-normal">(opsional)</span></label>
                        <input v-model="portForm.notes" type="text" placeholder="Keterangan tambahan rule DST-NAT" :class="inputClass" />
                    </div>
                </div>

                <label class="flex items-center gap-2.5 px-1 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                    <input v-model="portForm.sync_chr" type="checkbox" class="w-4 h-4 rounded border-slate-300 text-[#562FD6]" />
                    <span>{{ editingPortForward ? 'Update rule DST-NAT ini langsung di MikroTik CHR via API' : 'Push rule DST-NAT ini langsung ke MikroTik CHR via API' }}</span>
                </label>
            </form>

            <template #footer>
                <div class="flex items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showPortModal = false; editingPortForward = null"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="vpn-port-form"
                        :disabled="portForm.processing"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-60 cursor-pointer"
                    >
                        <Loader2 v-if="portForm.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else-if="editingPortForward" class="w-4 h-4" />
                        <Plus v-else class="w-4 h-4" />
                        <span>{{ editingPortForward ? 'Simpan Perubahan' : 'Buat DST-NAT Acak' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- MODAL 4: SCRIPT MIKROTIK CLIENT -->
        <AppModal
            :show="showScriptModal"
            max-width="2xl"
            title="Script Konfigurasi MikroTik Client"
            :subtitle="scriptData ? `${scriptData.peer_name} (${scriptData.vpn_ip} • ${scriptData.protocol?.toUpperCase()})` : 'Memuat script...'"
            icon-bg="bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]"
            @close="closeScriptModal"
        >
            <template #icon>
                <Terminal class="w-5 h-5" />
            </template>

            <div v-if="loadingScript" class="py-12 flex items-center justify-center gap-2 text-xs text-slate-500">
                <Loader2 class="w-4 h-4 animate-spin text-[#562FD6]" />
                <span>Menyiapkan script RouterOS...</span>
            </div>

            <div v-else-if="scriptData" class="space-y-3">
                <div class="flex items-center justify-between gap-2 text-xs text-slate-500 dark:text-slate-400">
                    <span>Paste seluruh script ini di <strong>New Terminal</strong> Winbox MikroTik tujuan:</span>
                    <button
                        type="button"
                        @click="copyText(scriptData.script, 'full-script')"
                        class="h-8 px-3 rounded-xl bg-[#562FD6] hover:bg-[#4A25B5] text-white text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer shrink-0"
                    >
                        <Check v-if="copiedKey === 'full-script'" class="w-3.5 h-3.5" />
                        <Copy v-else class="w-3.5 h-3.5" />
                        <span>{{ copiedKey === 'full-script' ? 'Tersalin!' : 'Salin Script' }}</span>
                    </button>
                </div>

                <pre class="p-4 rounded-2xl bg-[#0B1020] text-slate-100 font-mono text-[11px] leading-relaxed overflow-x-auto max-h-[55vh] border border-slate-800 select-all whitespace-pre">{{ scriptData.script }}</pre>

                <!-- Live Auto-Push Profile Status (RADIUS branch peers only) -->
                <div
                    v-if="scriptSyncState === 'watching'"
                    class="rounded-2xl border border-[#562FD6]/25 bg-[#562FD6]/5 dark:bg-[#562FD6]/10 px-4 py-3 flex items-center gap-2.5 text-xs text-[#562FD6] dark:text-[#A78BFA]"
                >
                    <Loader2 class="w-4 h-4 animate-spin shrink-0" />
                    <span>{{ scriptSyncMessage }}</span>
                </div>
                <div
                    v-else-if="scriptSyncState === 'synced'"
                    class="rounded-2xl border border-emerald-500/25 bg-emerald-500/10 px-4 py-3 flex items-center gap-2.5 text-xs text-emerald-700 dark:text-emerald-300 font-semibold"
                >
                    <CheckCircle2 class="w-4 h-4 shrink-0" />
                    <span>{{ scriptSyncMessage }}</span>
                </div>
            </div>
        </AppModal>
    </AppLayout>
</template>
