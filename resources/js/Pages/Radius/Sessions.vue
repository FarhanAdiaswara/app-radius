<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Clock,
    Database,
    HardDrive,
    History,
    Loader2,
    Power,
    Radio,
    RefreshCw,
    RotateCcw,
    Search,
    Trash2,
    Wifi,
    WifiOff,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { initEcho } from '../../echo';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';
import { useToast } from '../../Composables/useToast';
import { getCsrfHeaders } from '../../Utils/csrf';

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const pollIntervalOptions = [
    { value: 3, label: 'Auto-sync 3 dtk' },
    { value: 5, label: 'Auto-sync 5 dtk' },
    { value: 10, label: 'Auto-sync 10 dtk' },
    { value: 30, label: 'Auto-sync 30 dtk' },
    { value: 0, label: 'Pause Auto-sync' },
];

const props = defineProps({
    sessions: { type: Array, default: () => [] },
    summary: {
        type: Object,
        default: () => ({
            total: 0,
            hotspot: 0,
            pppoe: 0,
            radacct_count: 0,
            total_traffic_bytes: 0,
        }),
    },
    radiusStatus: { type: Object, default: () => ({ connected: false, error: null }) },
    lastSyncedAt: { type: String, default: null },
});

const page = usePage();

// Reactive live state hydrated from initial Inertia props & refreshed via Echo/Polling
const sessions = ref([...props.sessions]);
const summary = ref({ ...props.summary });
const radiusStatus = ref({ ...props.radiusStatus });
const lastSyncedAt = ref(props.lastSyncedAt);

// UI & Filter State
const viewMode = ref('online'); // 'online' | 'history'
const serviceFilter = ref('all'); // 'all' | 'hotspot' | 'pppoe'
const searchQuery = ref('');
const isSyncing = ref(false);
const actionNotice = ref(null);
let noticeTimer = null;

// Accounting History State
const historyRows = ref([]);
const historyLoading = ref(false);
const historyLoaded = ref(false);
const deletingHistoryId = ref(null);
const clearingHistory = ref(false);

// Kick modal & loading
const kickTarget = ref(null);
const kickingKey = ref(null);

// Realtime Reverb + Continuous Live Sync state
const wsStatus = ref('connecting'); // 'connected' | 'connecting' | 'fallback'
const pollIntervalSec = ref(3); // 3, 5, 10, 30, 0 (paused)
let pollTimer = null;
let echoChannel = null;
let tickerTimer = null;
const tickOffset = ref(0);

watch(
    () => [props.sessions, props.summary, props.radiusStatus, props.lastSyncedAt],
    () => {
        sessions.value = [...props.sessions];
        summary.value = { ...props.summary };
        radiusStatus.value = { ...props.radiusStatus };
        lastSyncedAt.value = props.lastSyncedAt;
        tickOffset.value = 0;
    }
);

const filteredSessions = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();

    return sessions.value.filter((item) => {
        if (serviceFilter.value !== 'all' && item.service_type !== serviceFilter.value) {
            return false;
        }
        if (!q) return true;

        return (
            (item.username || '').toLowerCase().includes(q) ||
            (item.framed_ip || '').toLowerCase().includes(q) ||
            (item.caller_id || '').toLowerCase().includes(q) ||
            (item.nas_ip || '').toLowerCase().includes(q) ||
            (item.nas_name || '').toLowerCase().includes(q) ||
            (item.acctsessionid || '').toLowerCase().includes(q)
        );
    });
});

const {
    currentPage,
    perPage,
    paginatedItems: paginatedSessions,
} = useTablePagination('sessions', filteredSessions, {
    defaultPerPage: 25,
    resetOn: [searchQuery, serviceFilter],
});

const filteredHistory = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();

    return historyRows.value.filter((item) => {
        if (serviceFilter.value !== 'all' && item.service_type !== serviceFilter.value) {
            return false;
        }
        if (!q) return true;

        return (
            (item.username || '').toLowerCase().includes(q) ||
            (item.framed_ip || '').toLowerCase().includes(q) ||
            (item.caller_id || '').toLowerCase().includes(q) ||
            (item.nas_ip || '').toLowerCase().includes(q) ||
            (item.nas_name || '').toLowerCase().includes(q) ||
            (item.status || '').toLowerCase().includes(q)
        );
    });
});

const finishedHistoryCount = computed(() =>
    historyRows.value.filter((row) => !row.is_online).length
);

const {
    currentPage: historyPage,
    perPage: historyPerPage,
    paginatedItems: paginatedHistory,
} = useTablePagination('sessions-history', filteredHistory, {
    defaultPerPage: 25,
    resetOn: [searchQuery, serviceFilter],
});

const showNotice = (type, message) => {
    if (!message) return;
    if (type === 'success') toast.success(message);
    else if (type === 'error') toast.error(message);
    else if (type === 'warning') toast.warning(message);
    else toast.info(message);
};

// Format helpers
const formatBytes = (bytes) => {
    const val = Number(bytes || 0);
    if (val <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(val) / Math.log(1024)), units.length - 1);
    return `${(val / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 2)} ${units[i]}`;
};

const formatDuration = (seconds, live = true) => {
    if (seconds === null || seconds === undefined) return '-';
    const total = Math.max(0, Math.floor(Number(seconds) + (live ? tickOffset.value : 0)));
    const d = Math.floor(total / 86400);
    const h = Math.floor((total % 86400) / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const parts = [];
    if (d > 0) parts.push(`${d}d`);
    if (h > 0 || d > 0) parts.push(`${h}h`);
    parts.push(`${m}m`);
    parts.push(`${s}s`);
    return parts.join(' ');
};

const fetchHistory = async ({ silent = false } = {}) => {
    if (historyLoading.value) return;
    historyLoading.value = true;

    try {
        const res = await fetch('/radius/sessions/history?limit=500', {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || `HTTP ${res.status} saat memuat riwayat accounting.`);
        }

        historyRows.value = data.history || [];
        historyLoaded.value = true;
    } catch (err) {
        if (!silent) {
            showNotice('error', err.message || 'Gagal memuat RADIUS Accounting History.');
        }
    } finally {
        historyLoading.value = false;
    }
};

const switchViewMode = (mode) => {
    viewMode.value = mode;
    if (mode === 'history') {
        fetchHistory({ silent: false });
    }
};

const deleteHistoryRow = async (item) => {
    if (item.is_online) return;

    const ok = await confirmDialog({
        title: 'Hapus Riwayat Sesi?',
        message: 'Catatan accounting ini akan dihapus permanen dari tabel radacct FreeRADIUS.',
        detail: `${item.username} • ${item.start_time} (${item.status})`,
        confirmText: 'Ya, Hapus',
        variant: 'danger',
    });
    if (!ok) return;

    deletingHistoryId.value = item.radacct_id;
    try {
        const res = await fetch(`/radius/sessions/history/${item.radacct_id}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                ...getCsrfHeaders(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Gagal menghapus riwayat.');
        }

        historyRows.value = historyRows.value.filter((row) => row.radacct_id !== item.radacct_id);
        showNotice('success', data.message || 'Riwayat accounting berhasil dihapus.');
    } catch (err) {
        showNotice('error', err.message || 'Gagal menghapus riwayat accounting.');
    } finally {
        deletingHistoryId.value = null;
    }
};

const clearAllHistory = async () => {
    const ok = await confirmDialog({
        title: 'Bersihkan Semua Riwayat Accounting?',
        message: 'Semua catatan sesi yang sudah selesai di tabel radacct akan dihapus permanen. Sesi yang sedang Online tetap aman.',
        detail: `${finishedHistoryCount.value} riwayat selesai akan dihapus`,
        confirmText: 'Ya, Clear History',
        variant: 'danger',
    });
    if (!ok) return;

    clearingHistory.value = true;
    try {
        const res = await fetch('/radius/sessions/history', {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                ...getCsrfHeaders(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Gagal membersihkan riwayat.');
        }

        historyRows.value = historyRows.value.filter((row) => row.is_online);
        showNotice('success', data.message || 'Riwayat accounting berhasil dibersihkan.');
    } catch (err) {
        showNotice('error', err.message || 'Gagal membersihkan riwayat accounting.');
    } finally {
        clearingHistory.value = false;
    }
};

const formatTime = (iso) => {
    if (!iso) return '-';
    try {
        return new Date(iso).toLocaleTimeString('id-ID', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    } catch {
        return iso;
    }
};

// Stream / Sync active sessions from FreeRADIUS radacct
const fetchStream = async ({ broadcast = false, silent = false } = {}) => {
    if (isSyncing.value) return;
    isSyncing.value = true;

    try {
        const params = new URLSearchParams();
        if (broadcast) params.set('broadcast', '1');

        const queryStr = params.toString();
        const res = await fetch(`/radius/sessions/stream${queryStr ? `?${queryStr}` : ''}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (!res.ok) {
            throw new Error(`HTTP ${res.status} saat mengambil data sesi.`);
        }

        const data = await res.json();
        sessions.value = data.sessions || [];
        summary.value = data.summary || summary.value;
        radiusStatus.value = data.radiusStatus || radiusStatus.value;
        lastSyncedAt.value = data.lastSyncedAt || new Date().toISOString();
        tickOffset.value = 0;

        if (!silent) {
            showNotice('success', 'Data sesi aktif FreeRADIUS berhasil disinkronkan.');
        }
    } catch (err) {
        if (!silent) {
            showNotice('error', err.message || 'Gagal menyinkronkan data sesi.');
        }
    } finally {
        isSyncing.value = false;
    }
};

// Kick active user session using global custom ConfirmModal
const confirmKick = async (session) => {
    const ok = await confirmDialog({
        title: 'Putus Sesi Aktif?',
        message: 'User akan langsung diputus dari router MikroTik dan sesi aktif pada tabel radacct ditutup.',
        detail: `${session.username} (${session.service_type === 'pppoe' ? 'PPPoE' : 'Hotspot'} • ${session.framed_ip})`,
        confirmText: 'Ya, Putus Sesi',
        variant: 'danger',
    });
    if (!ok) return;
    kickTarget.value = session;
    await executeKick();
};

const executeKick = async () => {
    if (!kickTarget.value) return;
    const target = kickTarget.value;
    kickingKey.value = target.key;

    try {
        const res = await fetch('/radius/sessions/kick', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...getCsrfHeaders(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                username: target.username,
                nas_ip: target.nas_ip || null,
                service_type: target.service_type,
                radacct_id: target.radacct_id,
            }),
        });

        const data = await res.json();

        if (Array.isArray(data.sessions)) {
            sessions.value = data.sessions;
        }
        if (data.summary) summary.value = data.summary;
        if (data.radiusStatus) radiusStatus.value = data.radiusStatus;
        if (data.lastSyncedAt) lastSyncedAt.value = data.lastSyncedAt;

        if (data.success) {
            showNotice('success', data.message || `Sesi ${target.username} berhasil diputus.`);
        } else {
            showNotice('error', data.message || data.mikrotik_error || `Gagal memutus sesi ${target.username}.`);
        }
    } catch (err) {
        showNotice('error', err.message || 'Terjadi kesalahan saat memutus sesi.');
    } finally {
        kickingKey.value = null;
        kickTarget.value = null;
    }
};

// Live auto-refresh (keeps radacct changes from external FreeRADIUS daemon live even when Reverb WS is connected)
const stopPolling = () => {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
};

const startPolling = () => {
    stopPolling();
    if (pollIntervalSec.value <= 0) return;

    pollTimer = setInterval(() => {
        if (document.visibilityState === 'visible') {
            fetchStream({ silent: true });
        }
    }, pollIntervalSec.value * 1000);
};

const handleVisibilityChange = () => {
    if (document.visibilityState === 'visible') {
        fetchStream({ silent: true });
    }
};

watch(pollIntervalSec, () => {
    startPolling();
});

// Setup Laravel Reverb / Echo + live radacct auto-sync
const setupRealtime = () => {
    const reverbConfig = page.props.reverb || {};

    if (!reverbConfig.enabled || !reverbConfig.key) {
        wsStatus.value = 'fallback';
        return;
    }

    try {
        const echo = initEcho(reverbConfig);
        if (!echo) {
            wsStatus.value = 'fallback';
            return;
        }

        const connection = echo.connector?.pusher?.connection;

        if (connection) {
            if (connection.state === 'connected') {
                wsStatus.value = 'connected';
            }
            connection.bind('connected', () => {
                wsStatus.value = 'connected';
            });
            connection.bind('connecting', () => {
                if (wsStatus.value !== 'connected') wsStatus.value = 'connecting';
            });
            connection.bind('unavailable', () => {
                wsStatus.value = 'fallback';
            });
            connection.bind('disconnected', () => {
                wsStatus.value = 'fallback';
            });
            connection.bind('failed', () => {
                wsStatus.value = 'fallback';
            });
        }

        echoChannel = echo.private('radius.sessions');
        echoChannel.listen('.session.updated', (event) => {
            if (Array.isArray(event?.sessions)) {
                sessions.value = event.sessions;
                if (event.summary) summary.value = event.summary;
                if (event.radiusStatus) radiusStatus.value = event.radiusStatus;
                lastSyncedAt.value = event.lastSyncedAt || new Date().toISOString();
                tickOffset.value = 0;
            } else {
                fetchStream({ silent: true });
            }

            if (event?.message) {
                showNotice('info', `[Realtime] ${event.message}`);
            }
        });

        setTimeout(() => {
            if (wsStatus.value !== 'connected') {
                wsStatus.value = 'fallback';
            }
        }, 3500);
    } catch {
        wsStatus.value = 'fallback';
    }
};

onMounted(() => {
    setupRealtime();
    startPolling();
    document.addEventListener('visibilitychange', handleVisibilityChange);

    tickerTimer = setInterval(() => {
        tickOffset.value += 1;
    }, 1000);
});

onBeforeUnmount(() => {
    stopPolling();
    document.removeEventListener('visibilitychange', handleVisibilityChange);
    if (tickerTimer) clearInterval(tickerTimer);
    if (noticeTimer) clearTimeout(noticeTimer);
    if (echoChannel) {
        echoChannel.stopListening('.session.updated');
    }
});
</script>

<template>
    <Head title="Sesi Aktif RADIUS" />

    <AppLayout title="Sesi Aktif RADIUS">
        <div class="space-y-5">
            <!-- Top Realtime Control Strip -->
            <div class="air-card p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <!-- Realtime / Fallback Pill -->
                        <div
                            :class="[
                                'inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold border',
                                wsStatus === 'connected'
                                    ? 'bg-emerald-50 border-emerald-200 text-emerald-700 dark:bg-emerald-500/10 dark:border-emerald-500/30 dark:text-emerald-300'
                                    : wsStatus === 'connecting'
                                        ? 'bg-sky-50 border-sky-200 text-sky-700 dark:bg-sky-500/10 dark:border-sky-500/30 dark:text-sky-300'
                                        : 'bg-amber-50 border-amber-200 text-amber-700 dark:bg-amber-500/10 dark:border-amber-500/30 dark:text-amber-300',
                            ]"
                        >
                            <span
                                :class="[
                                    'w-2 h-2 rounded-full',
                                    wsStatus === 'connected'
                                        ? 'bg-emerald-500 animate-pulse'
                                        : wsStatus === 'connecting'
                                            ? 'bg-sky-500 animate-ping'
                                            : 'bg-amber-500',
                                ]"
                            />
                            <span v-if="wsStatus === 'connected'">Realtime (Reverb WS)</span>
                            <span v-else-if="wsStatus === 'connecting'">Menghubungkan Reverb...</span>
                            <span v-else>
                                Polling Fallback{{ pollIntervalSec > 0 ? ` (${pollIntervalSec}d)` : ' (Pause)' }}
                            </span>
                        </div>

                        <div class="w-36">
                            <AppSelect
                                v-model="pollIntervalSec"
                                :options="pollIntervalOptions"
                                size="sm"
                                :menu-min-width="165"
                                title="Interval auto-sync perubahan radacct dari FreeRADIUS"
                                trigger-class="!bg-slate-50 dark:!bg-slate-900"
                            />
                        </div>
                    </div>

                    <button
                        type="button"
                        :disabled="isSyncing"
                        @click="fetchStream({ broadcast: true })"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-100 disabled:opacity-50 transition-colors cursor-pointer"
                    >
                        <RefreshCw :class="['w-3.5 h-3.5', isSyncing ? 'animate-spin' : '']" />
                        <span>Sync Sekarang</span>
                    </button>
                </div>

                <!-- Action Notice Banner -->
                <Transition
                    enter-active-class="transition duration-200 ease-out"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                    leave-active-class="transition duration-150 ease-in"
                    leave-from-class="opacity-100"
                    leave-to-class="opacity-0"
                >
                    <div
                        v-if="actionNotice"
                        class="mt-3 flex items-center justify-between gap-3 rounded-xl border px-3.5 py-2.5 text-xs font-medium"
                        :class="{
                            'bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-950/60 dark:border-emerald-800/80 dark:text-emerald-200': actionNotice.type === 'success',
                            'bg-rose-50 border-rose-200 text-rose-800 dark:bg-rose-950/60 dark:border-rose-800/80 dark:text-rose-200': actionNotice.type === 'error',
                            'bg-indigo-50 border-indigo-200 text-indigo-800 dark:bg-indigo-950/60 dark:border-indigo-800/80 dark:text-indigo-200': actionNotice.type === 'info',
                        }"
                    >
                        <span>{{ actionNotice.message }}</span>
                        <button type="button" class="opacity-70 hover:opacity-100 cursor-pointer" @click="actionNotice = null">
                            <X class="w-4 h-4" />
                        </button>
                    </div>
                </Transition>
            </div>

            <!-- RADIUS DB Error Banner -->
            <div
                v-if="!radiusStatus.connected"
                class="rounded-2xl border border-rose-200 dark:border-rose-800/80 bg-rose-50/90 dark:bg-rose-950/40 p-4 flex items-start gap-3"
            >
                <div class="w-9 h-9 rounded-xl bg-rose-500/15 text-rose-600 dark:text-rose-400 flex items-center justify-center shrink-0">
                    <Database class="w-5 h-5" />
                </div>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-rose-800 dark:text-rose-200">
                            Koneksi Database FreeRADIUS (`radius`) Gagal
                        </h3>
                        <span class="text-[11px] font-mono px-2 py-0.5 rounded bg-rose-200/60 dark:bg-rose-900/70 text-rose-800 dark:text-rose-200">
                            {{ radiusStatus.host }}:{{ radiusStatus.port }}/{{ radiusStatus.database }}
                        </span>
                    </div>
                    <p class="text-xs text-rose-700 dark:text-rose-300 mt-1 break-words">
                        {{ radiusStatus.error || 'Tidak dapat terhubung ke database FreeRADIUS.' }}
                    </p>
                    <p class="text-[11px] text-rose-600/90 dark:text-rose-400/90 mt-2">
                        Periksa variabel <code class="font-mono font-semibold">RADIUS_DB_HOST</code>, <code class="font-mono font-semibold">RADIUS_DB_DATABASE</code>, <code class="font-mono font-semibold">RADIUS_DB_USERNAME</code>, dan <code class="font-mono font-semibold">RADIUS_DB_PASSWORD</code> di file <code class="font-mono">.env</code>.
                    </p>
                </div>
            </div>

            <!-- 3 Balanced FreeRADIUS KPI Cards (Airnow floating style) -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                <div class="air-card p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            Database RADIUS
                        </span>
                        <span
                            :class="[
                                'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold',
                                radiusStatus.connected
                                    ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    : 'bg-rose-500/15 text-rose-600 dark:text-rose-400',
                            ]"
                        >
                            <Database class="w-3 h-3" />
                            {{ radiusStatus.connected ? 'Online' : 'Error' }}
                        </span>
                    </div>
                    <div class="mt-2.5">
                        <div class="text-2xl font-bold text-slate-900 dark:text-white">
                            {{ summary.radacct_count }}
                            <span class="text-xs font-normal text-slate-500 dark:text-slate-400">baris radacct aktif</span>
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400 mt-1 font-mono truncate">
                            {{ radiusStatus.host }} / {{ radiusStatus.database }}
                        </div>
                    </div>
                </div>

                <div class="air-card p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            Total Sesi Aktif
                        </span>
                        <Activity class="w-4 h-4 text-[#562FD6]" />
                    </div>
                    <div class="mt-2.5 flex items-baseline gap-2">
                        <span class="text-2xl font-bold text-slate-900 dark:text-white">{{ summary.total }}</span>
                        <span class="text-xs text-slate-500 dark:text-slate-400">online</span>
                    </div>
                    <div class="mt-1.5 flex items-center gap-3 text-xs">
                        <span class="inline-flex items-center gap-1 text-cyan-600 dark:text-cyan-400 font-medium">
                            <Wifi class="w-3.5 h-3.5" /> {{ summary.hotspot }} Hotspot
                        </span>
                        <span class="inline-flex items-center gap-1 text-violet-600 dark:text-violet-400 font-medium">
                            <Radio class="w-3.5 h-3.5" /> {{ summary.pppoe }} PPPoE
                        </span>
                    </div>
                </div>

                <div class="air-card p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            Trafik Sesi Aktif
                        </span>
                        <HardDrive class="w-4 h-4 text-[#14C3D6]" />
                    </div>
                    <div class="mt-2.5">
                        <div class="text-2xl font-bold text-slate-900 dark:text-white">
                            {{ formatBytes(summary.total_traffic_bytes) }}
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400 mt-1 flex items-center gap-1">
                            <Clock class="w-3 h-3" />
                            <span>Sinkron terakhir: {{ formatTime(lastSyncedAt) }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Active Sessions & Accounting History Card -->
            <div class="air-card overflow-hidden">
                <!-- Card Header: Title + Online/History Switcher + Clear History + Refresh -->
                <div class="px-5 py-4 border-b border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <div
                            :class="[
                                'w-9 h-9 rounded-2xl flex items-center justify-center shrink-0',
                                viewMode === 'history'
                                    ? 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]'
                                    : 'bg-emerald-500/12 text-emerald-600 dark:text-emerald-400',
                            ]"
                        >
                            <History v-if="viewMode === 'history'" class="w-4 h-4" />
                            <Activity v-else class="w-4 h-4" />
                        </div>
                        <h2 class="text-sm sm:text-base font-bold text-[#1B1642] dark:text-white">
                            <template v-if="viewMode === 'history'">
                                RADIUS Accounting History ({{ filteredHistory.length }})
                            </template>
                            <template v-else>
                                Daftar Sesi Aktif ({{ filteredSessions.length }})
                            </template>
                        </h2>
                    </div>

                    <!-- Right Action Switcher: Online | History | Clear History | Refresh -->
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="switchViewMode('online')"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer',
                                viewMode === 'online'
                                    ? 'bg-emerald-600 text-white shadow-sm shadow-emerald-600/25'
                                    : 'border border-slate-200 dark:border-slate-700 bg-slate-100/90 dark:bg-slate-800/80 hover:bg-slate-200/80 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200',
                            ]"
                        >
                            <span
                                :class="[
                                    'w-2 h-2 rounded-full',
                                    viewMode === 'online' ? 'bg-white' : 'bg-emerald-500',
                                ]"
                            />
                            <span>Online</span>
                        </button>

                        <button
                            type="button"
                            @click="switchViewMode('history')"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer',
                                viewMode === 'history'
                                    ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] text-white shadow-sm shadow-[#562FD6]/25'
                                    : 'border border-slate-200 dark:border-slate-700 bg-slate-100/90 dark:bg-slate-800/80 hover:bg-slate-200/80 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200',
                            ]"
                        >
                            <History class="w-3.5 h-3.5" />
                            <span>History</span>
                        </button>

                        <button
                            v-if="viewMode === 'history'"
                            type="button"
                            :disabled="clearingHistory || finishedHistoryCount === 0"
                            @click="clearAllHistory"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-bold bg-rose-600 hover:bg-rose-500 text-white shadow-sm shadow-rose-600/25 disabled:opacity-45 disabled:cursor-not-allowed transition-all cursor-pointer"
                            title="Hapus semua riwayat sesi yang sudah selesai (sesi Online tidak ikut terhapus)"
                        >
                            <Loader2 v-if="clearingHistory" class="w-3.5 h-3.5 animate-spin" />
                            <Trash2 v-else class="w-3.5 h-3.5" />
                            <span>Clear History</span>
                        </button>

                        <button
                            type="button"
                            :disabled="viewMode === 'history' ? historyLoading : isSyncing"
                            @click="viewMode === 'history' ? fetchHistory() : fetchStream({ broadcast: true })"
                            class="w-9 h-9 rounded-xl flex items-center justify-center border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-600 dark:text-slate-200 disabled:opacity-50 transition-colors cursor-pointer"
                            title="Refresh data"
                        >
                            <RefreshCw :class="['w-3.5 h-3.5', (viewMode === 'history' ? historyLoading : isSyncing) ? 'animate-spin' : '']" />
                        </button>
                    </div>
                </div>

                <!-- Sub-Toolbar: Search + Service Filter Tabs -->
                <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800/80 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative w-full sm:w-72">
                            <Search class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                v-model="searchQuery"
                                type="text"
                                placeholder="Search username / IP / MAC..."
                                class="w-full pl-9 pr-3 py-2 rounded-xl text-xs border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1a2238] text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                            />
                        </div>
                        <button
                            v-if="searchQuery.trim() || serviceFilter !== 'all'"
                            type="button"
                            @click="searchQuery = ''; serviceFilter = 'all'"
                            class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-rose-50 dark:hover:bg-rose-500/15 hover:text-rose-600 dark:hover:text-rose-300 hover:border-rose-200 dark:hover:border-rose-500/30 text-slate-600 dark:text-slate-300 transition-colors cursor-pointer shrink-0"
                            title="Reset semua filter"
                        >
                            <RotateCcw class="w-3.5 h-3.5" />
                            <span>Reset Filter</span>
                        </button>
                    </div>

                    <div class="inline-flex rounded-xl bg-slate-100 dark:bg-slate-900 p-1 border border-slate-200/70 dark:border-slate-800 self-start sm:self-auto">
                        <button
                            v-for="tab in [
                                { key: 'all', label: viewMode === 'online' ? `Semua (${summary.total})` : 'Semua' },
                                { key: 'hotspot', label: viewMode === 'online' ? `Hotspot (${summary.hotspot})` : 'Hotspot' },
                                { key: 'pppoe', label: viewMode === 'online' ? `PPPoE (${summary.pppoe})` : 'PPPoE' },
                            ]"
                            :key="tab.key"
                            type="button"
                            @click="serviceFilter = tab.key"
                            :class="[
                                'px-3 py-1 rounded-lg text-xs font-semibold transition-all cursor-pointer',
                                serviceFilter === tab.key
                                    ? 'bg-white dark:bg-[#562FD6] text-slate-900 dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                            ]"
                        >
                            {{ tab.label }}
                        </button>
                    </div>
                </div>

                <!-- ONLINE SESSIONS TABLE -->
                <template v-if="viewMode === 'online'">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 dark:bg-slate-900/70 text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                <tr>
                                    <th class="px-4 py-3 font-semibold">Username</th>
                                    <th class="px-4 py-3 font-semibold">Layanan</th>
                                    <th class="px-4 py-3 font-semibold">IP Address</th>
                                    <th class="px-4 py-3 font-semibold">MAC / Caller ID</th>
                                    <th class="px-4 py-3 font-semibold">NAS / Router</th>
                                    <th class="px-4 py-3 font-semibold">Uptime</th>
                                    <th class="px-4 py-3 font-semibold text-right">Upload / Download</th>
                                    <th class="px-4 py-3 font-semibold text-right">Aksi</th>
                                </tr>
                            </thead>

                            <tbody v-if="paginatedSessions.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                                <tr
                                    v-for="session in paginatedSessions"
                                    :key="session.key"
                                    class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors"
                                >
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-slate-900 dark:text-white">{{ session.username }}</div>
                                        <div v-if="session.acctsessionid" class="text-[10px] font-mono text-slate-400 truncate max-w-[140px]">
                                            ID: {{ session.acctsessionid }}
                                        </div>
                                    </td>

                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold',
                                                session.service_type === 'pppoe'
                                                    ? 'bg-violet-500/15 text-violet-700 dark:text-violet-300'
                                                    : 'bg-cyan-500/15 text-cyan-700 dark:text-cyan-300',
                                            ]"
                                        >
                                            <Radio v-if="session.service_type === 'pppoe'" class="w-3 h-3" />
                                            <Wifi v-else class="w-3 h-3" />
                                            {{ session.service_type === 'pppoe' ? 'PPPoE' : 'Hotspot' }}
                                        </span>
                                    </td>

                                    <td class="px-4 py-3 font-mono text-slate-700 dark:text-slate-200">
                                        {{ session.framed_ip }}
                                    </td>

                                    <td class="px-4 py-3 font-mono text-slate-500 dark:text-slate-400">
                                        {{ session.caller_id }}
                                    </td>

                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-slate-800 dark:text-slate-100">{{ session.nas_name || session.nas_ip }}</div>
                                        <div class="text-[10px] font-mono text-slate-400">{{ session.nas_ip }} • {{ session.nas_port }}</div>
                                    </td>

                                    <td class="px-4 py-3 font-mono text-slate-700 dark:text-slate-200 whitespace-nowrap">
                                        {{ session.uptime_seconds !== null ? formatDuration(session.uptime_seconds, true) : (session.uptime_label || '-') }}
                                    </td>

                                    <td class="px-4 py-3 text-right font-mono whitespace-nowrap">
                                        <div class="text-emerald-600 dark:text-emerald-400">
                                            &uarr; {{ formatBytes(session.input_octets) }}
                                        </div>
                                        <div class="text-sky-600 dark:text-sky-400">
                                            &darr; {{ formatBytes(session.output_octets) }}
                                        </div>
                                    </td>

                                    <td class="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            :disabled="kickingKey === session.key"
                                            @click="confirmKick(session)"
                                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-semibold bg-rose-500/10 hover:bg-rose-500 hover:text-white text-rose-600 dark:text-rose-400 border border-rose-500/20 disabled:opacity-50 transition-all cursor-pointer"
                                        >
                                            <Loader2 v-if="kickingKey === session.key" class="w-3 h-3 animate-spin" />
                                            <Power v-else class="w-3 h-3" />
                                            <span>Kick</span>
                                        </button>
                                    </td>
                                </tr>
                            </tbody>

                            <tbody v-else>
                                <tr>
                                    <td colspan="8" class="px-6 py-12 text-center">
                                        <div class="flex flex-col items-center justify-center text-slate-400 dark:text-slate-500">
                                            <WifiOff class="w-8 h-8 mb-2 opacity-60" />
                                            <p class="text-sm font-medium text-slate-600 dark:text-slate-300">
                                                Belum ada sesi aktif di FreeRADIUS (`radacct`)
                                            </p>
                                            <p class="text-xs mt-1 max-w-md">
                                                Halaman ini hanya menampilkan sesi yang terautentikasi melalui FreeRADIUS (<code class="font-mono">radacct</code> dengan <code class="font-mono">acctstoptime IS NULL</code>).
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        v-model:page="currentPage"
                        v-model:per-page="perPage"
                        :total="filteredSessions.length"
                    />
                </template>

                <!-- ACCOUNTING HISTORY TABLE -->
                <template v-else>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs whitespace-nowrap">
                            <thead class="bg-slate-50 dark:bg-slate-900/70 text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                                <tr>
                                    <th class="px-4 py-3 font-semibold text-center w-16">Action</th>
                                    <th class="px-4 py-3 font-semibold">Username</th>
                                    <th class="px-4 py-3 font-semibold">NAS IP</th>
                                    <th class="px-4 py-3 font-semibold">Client IP</th>
                                    <th class="px-4 py-3 font-semibold">MAC Address</th>
                                    <th class="px-4 py-3 font-semibold">Start Time</th>
                                    <th class="px-4 py-3 font-semibold">Uptime</th>
                                    <th class="px-4 py-3 font-semibold text-right">Upload</th>
                                    <th class="px-4 py-3 font-semibold text-right">Download</th>
                                    <th class="px-4 py-3 font-semibold">Status</th>
                                </tr>
                            </thead>

                            <tbody v-if="historyLoading && !historyLoaded">
                                <tr>
                                    <td colspan="10" class="px-6 py-12 text-center text-slate-400">
                                        <div class="inline-flex items-center gap-2 text-xs font-medium">
                                            <Loader2 class="w-4 h-4 animate-spin text-[#562FD6]" />
                                            <span>Memuat riwayat accounting FreeRADIUS...</span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>

                            <tbody v-else-if="paginatedHistory.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                                <tr
                                    v-for="item in paginatedHistory"
                                    :key="item.radacct_id"
                                    class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors"
                                >
                                    <td class="px-4 py-2.5 text-center">
                                        <span v-if="item.is_online" class="text-slate-300 dark:text-slate-600 select-none">-</span>
                                        <button
                                            v-else
                                            type="button"
                                            :disabled="deletingHistoryId === item.radacct_id"
                                            @click="deleteHistoryRow(item)"
                                            class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-500/15 disabled:opacity-40 transition-colors cursor-pointer"
                                            title="Hapus riwayat sesi ini"
                                        >
                                            <Loader2 v-if="deletingHistoryId === item.radacct_id" class="w-3.5 h-3.5 animate-spin" />
                                            <Trash2 v-else class="w-3.5 h-3.5" />
                                        </button>
                                    </td>

                                    <td class="px-4 py-2.5 font-mono font-bold text-slate-900 dark:text-white">
                                        {{ item.username }}
                                    </td>

                                    <td class="px-4 py-2.5 font-mono text-slate-700 dark:text-slate-200" :title="item.nas_name">
                                        {{ item.nas_ip }}
                                    </td>

                                    <td class="px-4 py-2.5 font-mono text-slate-700 dark:text-slate-200">
                                        {{ item.framed_ip }}
                                    </td>

                                    <td class="px-4 py-2.5 font-mono text-slate-500 dark:text-slate-400">
                                        {{ item.caller_id }}
                                    </td>

                                    <td class="px-4 py-2.5 font-mono text-slate-600 dark:text-slate-300">
                                        {{ item.start_time }}
                                    </td>

                                    <td class="px-4 py-2.5 font-mono text-slate-700 dark:text-slate-200">
                                        {{ formatDuration(item.uptime_seconds, item.is_online) }}
                                    </td>

                                    <td class="px-4 py-2.5 text-right font-mono text-slate-700 dark:text-slate-200">
                                        {{ formatBytes(item.input_octets) }}
                                    </td>

                                    <td class="px-4 py-2.5 text-right font-mono text-slate-700 dark:text-slate-200">
                                        {{ formatBytes(item.output_octets) }}
                                    </td>

                                    <td class="px-4 py-2.5">
                                        <span
                                            v-if="item.is_online"
                                            class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
                                        >
                                            Online
                                        </span>
                                        <span
                                            v-else
                                            class="font-mono text-slate-500 dark:text-slate-400"
                                        >
                                            {{ item.status }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>

                            <tbody v-else>
                                <tr>
                                    <td colspan="10" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                        <div class="flex flex-col items-center justify-center">
                                            <History class="w-8 h-8 mb-2 opacity-50" />
                                            <p class="text-sm font-medium text-slate-600 dark:text-slate-300">
                                                Belum ada riwayat accounting di FreeRADIUS (`radacct`)
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        v-model:page="historyPage"
                        v-model:per-page="historyPerPage"
                        :total="filteredHistory.length"
                    />
                </template>
            </div>
        </div>

    </AppLayout>
</template>
