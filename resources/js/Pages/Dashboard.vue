<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import {
    Activity,
    ArrowDown,
    ArrowLeftRight,
    ArrowUp,
    ArrowUpRight,
    CheckCircle2,
    Clock,
    Cpu,
    Database,
    FileCode2,
    HardDrive,
    Layers,
    MemoryStick,
    Pause,
    Play,
    Radio,
    RefreshCw,
    Server,
    Users,
    Wand2,
    Wifi,
    WifiOff,
} from 'lucide-vue-next';
import AppLayout from '../Layouts/AppLayout.vue';

const props = defineProps({
    stats: { type: Object, default: () => ({}) },
    dailyChart: { type: Array, default: () => [] },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    routers: { type: Array, default: () => [] },
    recentSessions: { type: Array, default: () => [] },
    branding: { type: Object, default: () => ({ hotspot_name: 'HANS NETWORK' }) },
    systemMetrics: { type: Object, default: () => null },
});

const hoveredDay = ref(null);
const metrics = ref(props.systemMetrics || null);
const refreshingMetrics = ref(false);
const liveMetricsEnabled = ref(true);
let metricsTimer = null;

const fetchSystemMetrics = async ({ silent = true } = {}) => {
    if (refreshingMetrics.value) return;
    refreshingMetrics.value = true;
    try {
        const res = await fetch('/dashboard/system-metrics', {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        if (!res.ok) return;
        const data = await res.json();
        if (data?.ok && data?.metrics) {
            metrics.value = data.metrics;
        }
    } catch {
        // Ignore transient network blips during live polling
    } finally {
        refreshingMetrics.value = false;
    }
};

const formatUptime = (seconds) => {
    if (seconds === null || seconds === undefined) return '-';
    const total = Math.max(0, Math.floor(Number(seconds)));
    const d = Math.floor(total / 86400);
    const h = Math.floor((total % 86400) / 3600);
    const m = Math.floor((total % 3600) / 60);
    const parts = [];
    if (d > 0) parts.push(`${d}h`);
    if (h > 0 || d > 0) parts.push(`${h}j`);
    parts.push(`${m}m`);
    return parts.join(' ');
};

const metricTone = (percent, enabled = true) => {
    if (!enabled) {
        return {
            badge: 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400',
            bar: 'bg-slate-300 dark:bg-slate-700',
            label: 'Nonaktif',
        };
    }
    const p = Number(percent || 0);
    if (p >= 85) {
        return {
            badge: 'bg-rose-500/12 text-rose-600 dark:text-rose-400',
            bar: 'bg-gradient-to-r from-rose-500 to-red-600',
            label: 'Kritis',
        };
    }
    if (p >= 70) {
        return {
            badge: 'bg-amber-500/12 text-amber-600 dark:text-amber-400',
            bar: 'bg-gradient-to-r from-amber-400 to-orange-500',
            label: 'Tinggi',
        };
    }
    return {
        badge: 'bg-emerald-500/12 text-emerald-600 dark:text-emerald-400',
        bar: 'bg-gradient-to-r from-[#14C3D6] to-[#562FD6]',
        label: 'Normal',
    };
};

onMounted(() => {
    metricsTimer = setInterval(() => {
        if (document.hidden || !liveMetricsEnabled.value) return;
        fetchSystemMetrics({ silent: true });
    }, 5000);
});

onBeforeUnmount(() => {
    if (metricsTimer) {
        clearInterval(metricsTimer);
        metricsTimer = null;
    }
});

const formatBytes = (bytes) => {
    const val = Number(bytes || 0);
    if (val <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(val) / Math.log(1024)), units.length - 1);
    return `${(val / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
};

const formatTime = (iso) => {
    if (!iso) return '-';
    try {
        return new Date(iso).toLocaleString('id-ID', {
            day: '2-digit',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return iso;
    }
};

// 14-day chart metrics
const chartTotal14d = computed(() =>
    props.dailyChart.reduce((sum, d) => sum + Number(d.hotspot || 0) + Number(d.pppoe || 0), 0)
);

const chartMax = computed(() => {
    const peaks = props.dailyChart.map((d) => Number(d.hotspot || 0) + Number(d.pppoe || 0));
    return Math.max(4, ...peaks);
});

const barPercent = (val) => {
    const n = Number(val || 0);
    if (n <= 0) return 0;
    return Math.max(10, Math.round((n / chartMax.value) * 100));
};

// Donut calculations (fix round-cap dot when one side is 0)
const hotspotUsers = computed(() => Number(props.stats.vouchers_count || 0));
const pppoeUsers = computed(() => Number(props.stats.pppoe_users_count || 0));
const totalUsersAll = computed(() => hotspotUsers.value + pppoeUsers.value);

const hotspotPct = computed(() =>
    totalUsersAll.value > 0 ? Math.round((hotspotUsers.value / totalUsersAll.value) * 100) : 0
);
const pppoePct = computed(() =>
    totalUsersAll.value > 0 ? 100 - hotspotPct.value : 0
);

const donutRadius = 58;
const donutCirc = 2 * Math.PI * donutRadius;

const hotspotArc = computed(() => {
    if (totalUsersAll.value <= 0) return 0;
    return donutCirc * (hotspotUsers.value / totalUsersAll.value);
});

const pppoeArc = computed(() => {
    if (totalUsersAll.value <= 0) return 0;
    return donutCirc * (pppoeUsers.value / totalUsersAll.value);
});

const quickActions = computed(() => [
    {
        title: 'Generate Voucher',
        sub: 'Buat batch Hotspot',
        href: '/radius/users',
        icon: Wand2,
        tone: 'bg-[#14C3D6]/12 text-[#0EA5B7] dark:text-[#22D3EE]',
    },
    {
        title: 'Users PPPoE',
        sub: `${props.stats.pppoe_users_count ?? 0} pelanggan`,
        href: '/radius/pppoe-users',
        icon: Radio,
        tone: 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]',
    },
    {
        title: 'RADIUS Profiles',
        sub: `${props.stats.profiles_count ?? 0} paket aktif`,
        href: '/radius/profiles',
        icon: Layers,
        tone: 'bg-sky-500/12 text-sky-600 dark:text-sky-400',
    },
    {
        title: 'Router & NAS',
        sub: `${props.stats.routers_count ?? 0} router`,
        href: '/radius/nas',
        icon: Server,
        tone: 'bg-emerald-500/12 text-emerald-600 dark:text-emerald-400',
    },
    {
        title: 'Template Voucher',
        sub: `${props.stats.templates_count ?? 0} desain`,
        href: '/radius/templates',
        icon: FileCode2,
        tone: 'bg-amber-500/12 text-amber-600 dark:text-amber-400',
    },
]);
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout title="Dashboard">
        <div class="space-y-6">
            <!-- DB Offline Alert -->
            <div
                v-if="!radiusConnected && radiusError"
                class="rounded-2xl border border-rose-200 dark:border-rose-800/80 bg-rose-50/90 dark:bg-rose-950/40 px-4 py-3 flex items-start gap-3 text-xs text-rose-700 dark:text-rose-300"
            >
                <Database class="w-4 h-4 shrink-0 mt-0.5 text-rose-500" />
                <div>
                    <span class="font-bold">Database FreeRADIUS offline:</span> {{ radiusError }}
                </div>
            </div>

            <!-- Row 1: 4 Executive KPI Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 sm:gap-5">
                <!-- KPI 1: Sesi Online -->
                <Link
                    href="/radius/sessions"
                    class="group air-card p-5 hover:-translate-y-0.5 hover:border-[#14C3D6]/40 transition-all flex flex-col justify-between"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                Sesi Online
                            </span>
                            <div class="mt-2 flex items-baseline gap-2">
                                <span class="text-3xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                                    {{ stats.active_sessions_count ?? 0 }}
                                </span>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
                                    Live
                                </span>
                            </div>
                        </div>
                        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#14C3D6] to-[#0EA5B7] text-white flex items-center justify-center shadow-lg shadow-[#14C3D6]/25 shrink-0 group-hover:scale-105 transition-transform">
                            <Activity class="w-5 h-5" />
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                        <span>{{ stats.active_hotspot_count ?? 0 }} Hotspot &bull; {{ stats.active_pppoe_count ?? 0 }} PPPoE</span>
                        <ArrowUpRight class="w-3.5 h-3.5 text-slate-300 group-hover:text-[#14C3D6] transition-colors" />
                    </div>
                </Link>

                <!-- KPI 2: Trafik Sesi Aktif -->
                <Link
                    href="/radius/sessions"
                    class="group air-card p-5 hover:-translate-y-0.5 hover:border-[#562FD6]/35 transition-all flex flex-col justify-between"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                Trafik Aktif
                            </span>
                            <div class="mt-2 text-3xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                                {{ formatBytes(stats.total_traffic_bytes) }}
                            </div>
                        </div>
                        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#411FA8] text-white flex items-center justify-center shadow-lg shadow-[#562FD6]/25 shrink-0 group-hover:scale-105 transition-transform">
                            <HardDrive class="w-5 h-5" />
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                        <span>Akumulasi sesi berjalan</span>
                        <ArrowUpRight class="w-3.5 h-3.5 text-slate-300 group-hover:text-[#562FD6] transition-colors" />
                    </div>
                </Link>

                <!-- KPI 3: Total Akun RADIUS -->
                <Link
                    href="/radius/users"
                    class="group air-card p-5 hover:-translate-y-0.5 hover:border-sky-400/40 transition-all flex flex-col justify-between"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                Total Akun
                            </span>
                            <div class="mt-2 text-3xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                                {{ totalUsersAll }}
                            </div>
                        </div>
                        <div class="w-11 h-11 rounded-2xl bg-sky-500/12 text-sky-600 dark:text-sky-400 flex items-center justify-center shrink-0 group-hover:scale-105 transition-transform">
                            <Users class="w-5 h-5" />
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                        <span>{{ hotspotUsers }} Hotspot &bull; {{ pppoeUsers }} PPPoE</span>
                        <ArrowUpRight class="w-3.5 h-3.5 text-slate-300 group-hover:text-sky-500 transition-colors" />
                    </div>
                </Link>

                <!-- KPI 4: Router NAS & Status DB -->
                <Link
                    href="/radius/nas"
                    prefetch
                    cache-for="30s"
                    class="group air-card p-5 hover:-translate-y-0.5 hover:border-emerald-400/40 transition-all flex flex-col justify-between"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                Router &amp; NAS
                            </span>
                            <div class="mt-2 flex items-baseline gap-2">
                                <span class="text-3xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                                    {{ stats.active_routers_count ?? 0 }}
                                </span>
                                <span class="text-xs font-semibold text-slate-400">
                                    / {{ stats.routers_count ?? 0 }} aktif
                                </span>
                            </div>
                        </div>
                        <div class="w-11 h-11 rounded-2xl bg-emerald-500/12 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0 group-hover:scale-105 transition-transform">
                            <Server class="w-5 h-5" />
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between text-xs">
                        <span
                            :class="[
                                'inline-flex items-center gap-1 font-semibold',
                                radiusConnected ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-500',
                            ]"
                        >
                            <Database class="w-3.5 h-3.5" />
                            {{ radiusConnected ? 'FreeRADIUS DB Online' : 'FreeRADIUS DB Offline' }}
                        </span>
                        <ArrowUpRight class="w-3.5 h-3.5 text-slate-300 group-hover:text-emerald-500 transition-colors" />
                    </div>
                </Link>
            </div>

            <!-- Row 1.5: Live VM / Server Resource Monitor (CPU, RAM, Disk, Swap) -->
            <div v-if="metrics" class="air-card p-5 sm:p-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-2xl bg-gradient-to-br from-[#562FD6]/15 to-[#14C3D6]/15 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center shrink-0 border border-[#562FD6]/15">
                            <Cpu class="w-5 h-5" />
                        </div>
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-sm sm:text-base font-bold text-[#1B1642] dark:text-white">
                                    Monitoring Resource Server / VM
                                </h2>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold font-mono bg-[#F6F7FB] dark:bg-[#0E1124] border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300 truncate max-w-[200px]">
                                    {{ metrics.hostname }}
                                </span>
                                <span
                                    v-if="metrics.uptime_seconds !== null && metrics.uptime_seconds !== undefined"
                                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                >
                                    <Clock class="w-3 h-3" />
                                    Uptime {{ formatUptime(metrics.uptime_seconds) }}
                                </span>
                            </div>
                            <p class="text-[11px] text-slate-400 mt-0.5 truncate">
                                {{ metrics.os }} &bull; PHP {{ metrics.php_version }}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <button
                            type="button"
                            @click="liveMetricsEnabled = !liveMetricsEnabled"
                            :class="[
                                'h-8 px-2.5 rounded-xl border text-[11px] font-bold inline-flex items-center gap-1.5 transition-colors cursor-pointer',
                                liveMetricsEnabled
                                    ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                    : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0E1124] text-slate-500 dark:text-slate-400',
                            ]"
                            :title="liveMetricsEnabled ? 'Jeda pembaruan otomatis 5 detik' : 'Aktifkan pembaruan otomatis 5 detik'"
                        >
                            <span
                                v-if="liveMetricsEnabled"
                                class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"
                            />
                            <Pause v-if="liveMetricsEnabled" class="w-3 h-3" />
                            <Play v-else class="w-3 h-3" />
                            <span>{{ liveMetricsEnabled ? 'Live 5d' : 'Dijeda' }}</span>
                        </button>

                        <button
                            type="button"
                            :disabled="refreshingMetrics"
                            @click="fetchSystemMetrics({ silent: false })"
                            class="h-8 w-8 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0E1124] hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 inline-flex items-center justify-center transition-colors cursor-pointer disabled:opacity-50"
                            title="Refresh metrik server sekarang"
                        >
                            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': refreshingMetrics }" />
                        </button>
                    </div>
                </div>

                <!-- 4 Resource Metric Tiles: CPU, RAM, Disk, Swap -->
                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5">
                    <!-- CPU -->
                    <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/80 bg-[#F8F9FD] dark:bg-[#0E1124]/70 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <Cpu class="w-3.5 h-3.5 text-[#562FD6] dark:text-[#A78BFA]" />
                                CPU
                            </span>
                            <span
                                class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                :class="metricTone(metrics.cpu?.percent).badge"
                            >
                                {{ metricTone(metrics.cpu?.percent).label }}
                            </span>
                        </div>
                        <div class="mt-2.5 flex items-baseline justify-between gap-2">
                            <span class="text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white font-mono">
                                {{ Number(metrics.cpu?.percent ?? 0).toFixed(1) }}%
                            </span>
                            <span class="text-[11px] font-semibold text-slate-500 dark:text-slate-400">
                                {{ metrics.cpu?.cores ?? 1 }} vCPU
                            </span>
                        </div>
                        <div class="mt-2.5 h-2 rounded-full bg-slate-200/80 dark:bg-slate-800 overflow-hidden">
                            <div
                                class="h-full rounded-full transition-all duration-500"
                                :class="metricTone(metrics.cpu?.percent).bar"
                                :style="{ width: `${Math.min(100, Math.max(0, Number(metrics.cpu?.percent ?? 0)))}%` }"
                            />
                        </div>
                        <p class="mt-2 text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                            Load: {{ metrics.cpu?.load_1m ?? 0 }} · {{ metrics.cpu?.load_5m ?? 0 }} · {{ metrics.cpu?.load_15m ?? 0 }}
                        </p>
                    </div>

                    <!-- RAM -->
                    <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/80 bg-[#F8F9FD] dark:bg-[#0E1124]/70 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <MemoryStick class="w-3.5 h-3.5 text-[#14C3D6]" />
                                RAM
                            </span>
                            <span
                                class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                :class="metricTone(metrics.ram?.percent).badge"
                            >
                                {{ metricTone(metrics.ram?.percent).label }}
                            </span>
                        </div>
                        <div class="mt-2.5 flex items-baseline justify-between gap-2">
                            <span class="text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white font-mono">
                                {{ Number(metrics.ram?.percent ?? 0).toFixed(1) }}%
                            </span>
                            <span class="text-[11px] font-semibold font-mono text-slate-500 dark:text-slate-400">
                                {{ formatBytes(metrics.ram?.total_bytes) }}
                            </span>
                        </div>
                        <div class="mt-2.5 h-2 rounded-full bg-slate-200/80 dark:bg-slate-800 overflow-hidden">
                            <div
                                class="h-full rounded-full transition-all duration-500"
                                :class="metricTone(metrics.ram?.percent).bar"
                                :style="{ width: `${Math.min(100, Math.max(0, Number(metrics.ram?.percent ?? 0)))}%` }"
                            />
                        </div>
                        <p class="mt-2 text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                            Terpakai {{ formatBytes(metrics.ram?.used_bytes) }} · Bebas {{ formatBytes(metrics.ram?.free_bytes) }}
                        </p>
                    </div>

                    <!-- DISK -->
                    <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/80 bg-[#F8F9FD] dark:bg-[#0E1124]/70 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <HardDrive class="w-3.5 h-3.5 text-sky-500" />
                                Disk ({{ metrics.disk?.mount || '/' }})
                            </span>
                            <span
                                class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                :class="metricTone(metrics.disk?.percent).badge"
                            >
                                {{ metricTone(metrics.disk?.percent).label }}
                            </span>
                        </div>
                        <div class="mt-2.5 flex items-baseline justify-between gap-2">
                            <span class="text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white font-mono">
                                {{ Number(metrics.disk?.percent ?? 0).toFixed(1) }}%
                            </span>
                            <span class="text-[11px] font-semibold font-mono text-slate-500 dark:text-slate-400">
                                {{ formatBytes(metrics.disk?.total_bytes) }}
                            </span>
                        </div>
                        <div class="mt-2.5 h-2 rounded-full bg-slate-200/80 dark:bg-slate-800 overflow-hidden">
                            <div
                                class="h-full rounded-full transition-all duration-500"
                                :class="metricTone(metrics.disk?.percent).bar"
                                :style="{ width: `${Math.min(100, Math.max(0, Number(metrics.disk?.percent ?? 0)))}%` }"
                            />
                        </div>
                        <p class="mt-2 text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                            Terpakai {{ formatBytes(metrics.disk?.used_bytes) }} · Sisa {{ formatBytes(metrics.disk?.free_bytes) }}
                        </p>
                    </div>

                    <!-- SWAP -->
                    <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/80 bg-[#F8F9FD] dark:bg-[#0E1124]/70 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <ArrowLeftRight class="w-3.5 h-3.5 text-amber-500" />
                                Swap
                            </span>
                            <span
                                class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                :class="metricTone(metrics.swap?.percent, metrics.swap?.enabled).badge"
                            >
                                {{ metricTone(metrics.swap?.percent, metrics.swap?.enabled).label }}
                            </span>
                        </div>
                        <div class="mt-2.5 flex items-baseline justify-between gap-2">
                            <span class="text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white font-mono">
                                {{ metrics.swap?.enabled ? `${Number(metrics.swap?.percent ?? 0).toFixed(1)}%` : 'Off' }}
                            </span>
                            <span class="text-[11px] font-semibold font-mono text-slate-500 dark:text-slate-400">
                                {{ metrics.swap?.enabled ? formatBytes(metrics.swap?.total_bytes) : '0 B' }}
                            </span>
                        </div>
                        <div class="mt-2.5 h-2 rounded-full bg-slate-200/80 dark:bg-slate-800 overflow-hidden">
                            <div
                                class="h-full rounded-full transition-all duration-500"
                                :class="metricTone(metrics.swap?.percent, metrics.swap?.enabled).bar"
                                :style="{ width: metrics.swap?.enabled ? `${Math.min(100, Math.max(0, Number(metrics.swap?.percent ?? 0)))}%` : '0%' }"
                            />
                        </div>
                        <p class="mt-2 text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate">
                            <template v-if="metrics.swap?.enabled">
                                Terpakai {{ formatBytes(metrics.swap?.used_bytes) }} · Bebas {{ formatBytes(metrics.swap?.free_bytes) }}
                            </template>
                            <template v-else>
                                Swap tidak dialokasikan di VM/LXC
                            </template>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Row 2: Daily Sessions Chart (8 cols) + Account Distribution Donut (4 cols) -->
            <div class="grid grid-cols-1 xl:grid-cols-12 gap-5 items-stretch">
                <!-- Left: 14-Day Sessions Chart -->
                <div class="xl:col-span-8 air-card p-5 sm:p-6 flex flex-col justify-between">
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                                    Aktivitas Sesi Harian
                                </h2>
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#F6F7FB] dark:bg-[#0E1124] border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300">
                                    {{ chartTotal14d }} login / 14 hari
                                </span>
                            </div>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Riwayat autentikasi berhasil dari tabel <code class="font-mono">radacct</code>
                            </p>
                        </div>

                        <div class="flex items-center gap-4 text-xs font-medium text-slate-500 dark:text-slate-400">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="w-2.5 h-2.5 rounded-full bg-[#14C3D6]" />
                                Hotspot
                            </span>
                            <span class="inline-flex items-center gap-1.5">
                                <span class="w-2.5 h-2.5 rounded-full bg-[#562FD6]" />
                                PPPoE
                            </span>
                        </div>
                    </div>

                    <!-- Interactive Bar Chart with Y-axis ticks & Hover Popover -->
                    <div class="relative h-52 pt-4 flex gap-3">
                        <!-- Y-Axis Labels -->
                        <div class="flex flex-col justify-between pb-6 text-[10px] font-mono text-slate-400 text-right w-7 shrink-0 select-none">
                            <span>{{ chartMax }}</span>
                            <span>{{ Math.round(chartMax / 2) }}</span>
                            <span>0</span>
                        </div>

                        <!-- Chart Plot Area -->
                        <div class="relative flex-1 h-full">
                            <!-- Horizontal dashed gridlines -->
                            <div class="absolute inset-0 flex flex-col justify-between pointer-events-none pb-6">
                                <div v-for="line in 3" :key="line" class="border-b border-dashed border-slate-200/80 dark:border-slate-800/80 w-full" />
                            </div>

                            <!-- Bars -->
                            <div class="relative z-10 h-full flex items-end justify-between gap-1.5 sm:gap-2.5 pb-6 px-1">
                                <div
                                    v-for="day in dailyChart"
                                    :key="day.date"
                                    class="relative flex-1 h-full flex flex-col items-center justify-end group cursor-pointer"
                                    @mouseenter="hoveredDay = day"
                                    @mouseleave="hoveredDay = null"
                                >
                                    <!-- Floating Tooltip -->
                                    <div
                                        v-if="hoveredDay?.date === day.date"
                                        class="absolute -top-11 left-1/2 -translate-x-1/2 z-20 pointer-events-none whitespace-nowrap px-2.5 py-1.5 rounded-xl bg-[#1B1642] dark:bg-slate-950 text-white text-[10px] font-semibold shadow-lg border border-white/10"
                                    >
                                        <div class="text-slate-300 font-normal mb-0.5">{{ day.label }}</div>
                                        <div class="flex items-center gap-2">
                                            <span class="text-[#22D3EE]">HS: {{ day.hotspot }}</span>
                                            <span class="text-[#A78BFA]">PPP: {{ day.pppoe }}</span>
                                        </div>
                                    </div>

                                    <div class="w-full max-w-[18px] h-full flex flex-col justify-end items-center gap-0.5">
                                        <!-- Hotspot Cyan Segment -->
                                        <div
                                            v-if="day.hotspot > 0"
                                            class="w-full rounded-full bg-gradient-to-t from-[#0EA5B7] to-[#22D3EE] transition-all duration-300 group-hover:brightness-110"
                                            :style="{ height: `${barPercent(day.hotspot)}%` }"
                                        />
                                        <!-- PPPoE Purple Segment -->
                                        <div
                                            v-if="day.pppoe > 0"
                                            class="w-full rounded-full bg-gradient-to-t from-[#411FA8] to-[#7C5CFA] transition-all duration-300 group-hover:brightness-110"
                                            :style="{ height: `${barPercent(day.pppoe)}%` }"
                                        />
                                        <!-- Subtle empty dot when 0 -->
                                        <div
                                            v-if="day.hotspot === 0 && day.pppoe === 0"
                                            class="w-2.5 h-2.5 rounded-full bg-slate-200/80 dark:bg-slate-800 group-hover:bg-slate-300 dark:group-hover:bg-slate-700 transition-colors"
                                        />
                                    </div>
                                </div>
                            </div>

                            <!-- Bottom Date Labels -->
                            <div class="absolute bottom-0 inset-x-1 flex items-center justify-between text-[10px] font-medium text-slate-400">
                                <span>{{ dailyChart[0]?.label }}</span>
                                <span>{{ dailyChart[Math.floor(dailyChart.length / 2)]?.label }}</span>
                                <span>{{ dailyChart[dailyChart.length - 1]?.label }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right: Account & Profile Distribution Card -->
                <div class="xl:col-span-4 air-card p-5 sm:p-6 flex flex-col justify-between bg-gradient-to-b from-white to-[#F7F8FE] dark:from-[#161B33] dark:to-[#13172C]">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                                Distribusi Akun
                            </h2>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Hotspot vs PPPoE terdaftar
                            </p>
                        </div>
                        <span class="px-2.5 py-1 rounded-xl text-[11px] font-bold bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA]">
                            {{ stats.profiles_count ?? 0 }} Paket
                        </span>
                    </div>

                    <!-- Clean Donut Ring (only renders non-zero arcs!) -->
                    <div class="relative my-4 flex items-center justify-center">
                        <svg class="w-40 h-40 -rotate-90" viewBox="0 0 150 150">
                            <circle
                                cx="75"
                                cy="75"
                                :r="donutRadius"
                                fill="none"
                                stroke="currentColor"
                                class="text-slate-100 dark:text-slate-800/80"
                                stroke-width="14"
                            />
                            <circle
                                v-if="hotspotArc > 0"
                                cx="75"
                                cy="75"
                                :r="donutRadius"
                                fill="none"
                                stroke="#14C3D6"
                                stroke-width="14"
                                :stroke-linecap="pppoeArc > 0 ? 'butt' : 'round'"
                                :stroke-dasharray="`${hotspotArc} ${donutCirc}`"
                            />
                            <circle
                                v-if="pppoeArc > 0"
                                cx="75"
                                cy="75"
                                :r="donutRadius"
                                fill="none"
                                stroke="#562FD6"
                                stroke-width="14"
                                :stroke-linecap="hotspotArc > 0 ? 'butt' : 'round'"
                                :stroke-dasharray="`${pppoeArc} ${donutCirc}`"
                                :stroke-dashoffset="`-${hotspotArc}`"
                            />
                        </svg>
                        <div class="absolute inset-0 flex flex-col items-center justify-center text-center">
                            <span class="text-3xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                                {{ totalUsersAll }}
                            </span>
                            <span class="text-[11px] font-medium text-slate-400 mt-0.5">
                                Total Akun
                            </span>
                        </div>
                    </div>

                    <!-- Breakdown Rows -->
                    <div class="grid grid-cols-2 gap-2.5">
                        <Link
                            href="/radius/users"
                            class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-white/80 dark:bg-[#0e1427]/70 px-3.5 py-2.5 hover:border-[#14C3D6]/50 transition-colors"
                        >
                            <div class="flex items-center justify-between text-[11px] text-slate-500 dark:text-slate-400">
                                <span class="inline-flex items-center gap-1.5 font-semibold">
                                    <span class="w-2 h-2 rounded-full bg-[#14C3D6]" />
                                    Hotspot
                                </span>
                                <span class="font-mono font-bold text-[#0EA5B7] dark:text-[#22D3EE]">{{ hotspotPct }}%</span>
                            </div>
                            <div class="mt-1 text-base font-extrabold text-[#1B1642] dark:text-white">
                                {{ hotspotUsers }}
                            </div>
                        </Link>

                        <Link
                            href="/radius/pppoe-users"
                            class="rounded-2xl border border-slate-200/70 dark:border-slate-800 bg-white/80 dark:bg-[#0e1427]/70 px-3.5 py-2.5 hover:border-[#562FD6]/50 transition-colors"
                        >
                            <div class="flex items-center justify-between text-[11px] text-slate-500 dark:text-slate-400">
                                <span class="inline-flex items-center gap-1.5 font-semibold">
                                    <span class="w-2 h-2 rounded-full bg-[#562FD6]" />
                                    PPPoE
                                </span>
                                <span class="font-mono font-bold text-[#562FD6] dark:text-[#A78BFA]">{{ pppoePct }}%</span>
                            </div>
                            <div class="mt-1 text-base font-extrabold text-[#1B1642] dark:text-white">
                                {{ pppoeUsers }}
                            </div>
                        </Link>
                    </div>
                </div>
            </div>

            <!-- Row 3: Compact Horizontal Quick Actions -->
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                <Link
                    v-for="item in quickActions"
                    :key="item.href"
                    :href="item.href"
                    prefetch
                    cache-for="30s"
                    class="group air-card px-4 py-3.5 hover:-translate-y-0.5 hover:border-[#562FD6]/30 transition-all flex items-center gap-3"
                >
                    <div :class="['w-10 h-10 rounded-xl flex items-center justify-center shrink-0 group-hover:scale-105 transition-transform', item.tone]">
                        <component :is="item.icon" class="w-4 h-4" />
                    </div>
                    <div class="min-w-0">
                        <div class="text-xs font-bold text-[#1B1642] dark:text-white truncate">
                            {{ item.title }}
                        </div>
                        <div class="text-[11px] text-slate-400 truncate mt-0.5">
                            {{ item.sub }}
                        </div>
                    </div>
                </Link>
            </div>

            <!-- Row 4: Recent Active Sessions (8 cols) + Registered Routers Status (4 cols) -->
            <div class="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                <!-- Left: Recent Active Sessions -->
                <div class="xl:col-span-8 air-card overflow-hidden">
                    <div class="px-5 sm:px-6 py-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-xl bg-emerald-500/12 text-emerald-600 dark:text-emerald-400 flex items-center justify-center">
                                <Activity class="w-4 h-4" />
                            </div>
                            <div>
                                <h2 class="text-sm font-bold text-[#1B1642] dark:text-white">
                                    Sesi Aktif Terbaru
                                </h2>
                                <p class="text-[11px] text-slate-400">
                                    6 koneksi online terakhir di FreeRADIUS
                                </p>
                            </div>
                        </div>
                        <Link
                            href="/radius/sessions"
                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl text-xs font-bold bg-[#F6F7FB] dark:bg-slate-800 hover:bg-[#562FD6]/10 text-[#4A24B7] dark:text-[#A78BFA] transition-colors"
                        >
                            <span>Lihat semua</span>
                            <ArrowUpRight class="w-3.5 h-3.5" />
                        </Link>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs whitespace-nowrap">
                            <thead class="bg-slate-50/80 dark:bg-[#0e1528] text-[11px] text-slate-400 uppercase tracking-wider">
                                <tr>
                                    <th class="px-5 py-3 font-semibold">User &amp; Layanan</th>
                                    <th class="px-4 py-3 font-semibold">IP / Router NAS</th>
                                    <th class="px-4 py-3 font-semibold">Waktu Login</th>
                                    <th class="px-5 py-3 font-semibold text-right">Upload / Download</th>
                                </tr>
                            </thead>
                            <tbody v-if="recentSessions.length > 0" class="divide-y divide-slate-100/90 dark:divide-slate-800/80">
                                <tr
                                    v-for="s in recentSessions"
                                    :key="s.id"
                                    class="hover:bg-[#F6F7FB]/80 dark:hover:bg-slate-800/40 transition-colors"
                                >
                                    <td class="px-5 py-3">
                                        <div class="flex items-center gap-2.5">
                                            <span
                                                :class="[
                                                    'w-8 h-8 rounded-xl flex items-center justify-center shrink-0',
                                                    s.service_type === 'pppoe'
                                                        ? 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]'
                                                        : 'bg-[#14C3D6]/15 text-[#0FA8B9] dark:text-[#22D3EE]',
                                                ]"
                                            >
                                                <Radio v-if="s.service_type === 'pppoe'" class="w-4 h-4" />
                                                <Wifi v-else class="w-4 h-4" />
                                            </span>
                                            <div>
                                                <div class="font-bold font-mono text-[#1B1642] dark:text-white">{{ s.username }}</div>
                                                <div class="text-[10px] font-semibold uppercase text-slate-400">{{ s.service_type }}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 font-mono">
                                        <div class="text-slate-700 dark:text-slate-200">{{ s.framed_ip }}</div>
                                        <div class="text-[10px] text-slate-400">{{ s.nas_name }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-slate-500 dark:text-slate-400">
                                        {{ formatTime(s.started_at) }}
                                    </td>
                                    <td class="px-5 py-3 text-right font-mono">
                                        <div class="inline-flex items-center gap-2.5">
                                            <span class="inline-flex items-center gap-0.5 text-emerald-600 dark:text-emerald-400 font-semibold">
                                                <ArrowUp class="w-3 h-3" />{{ formatBytes(s.input_octets) }}
                                            </span>
                                            <span class="inline-flex items-center gap-0.5 text-sky-600 dark:text-sky-400 font-semibold">
                                                <ArrowDown class="w-3 h-3" />{{ formatBytes(s.output_octets) }}
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                            <tbody v-else>
                                <tr>
                                    <td colspan="4" class="px-6 py-12 text-center text-slate-400">
                                        <div class="flex flex-col items-center justify-center">
                                            <WifiOff class="w-7 h-7 mb-2 opacity-50" />
                                            <span class="text-xs font-medium">Belum ada sesi aktif di FreeRADIUS saat ini.</span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Right: Registered MikroTik Routers & NAS List -->
                <div class="xl:col-span-4 air-card overflow-hidden">
                    <div class="px-5 py-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-xl bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA] flex items-center justify-center">
                                <Server class="w-4 h-4" />
                            </div>
                            <div>
                                <h2 class="text-sm font-bold text-[#1B1642] dark:text-white">
                                    Router MikroTik
                                </h2>
                                <p class="text-[11px] text-slate-400">
                                    {{ stats.active_routers_count ?? 0 }} aktif dari {{ stats.routers_count ?? 0 }} NAS
                                </p>
                            </div>
                        </div>
                        <Link
                            href="/radius/nas"
                            class="text-xs font-bold text-[#4A24B7] dark:text-[#A78BFA] hover:underline"
                        >
                            Kelola &rarr;
                        </Link>
                    </div>

                    <div v-if="routers.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                        <div
                            v-for="r in routers"
                            :key="r.id"
                            class="px-5 py-3.5 flex items-center justify-between gap-3 hover:bg-[#F6F7FB]/70 dark:hover:bg-slate-800/30 transition-colors"
                        >
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span
                                        :class="[
                                            'w-2 h-2 rounded-full shrink-0',
                                            r.is_active ? 'bg-emerald-500' : 'bg-slate-300 dark:bg-slate-600',
                                        ]"
                                    />
                                    <span class="text-xs font-bold text-[#1B1642] dark:text-white truncate">
                                        {{ r.name }}
                                    </span>
                                </div>
                                <div class="mt-0.5 pl-4 text-[11px] font-mono text-slate-400 truncate">
                                    {{ r.host }}:{{ r.port }}
                                </div>
                            </div>

                            <span
                                :class="[
                                    'shrink-0 px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase',
                                    r.service_type === 'pppoe'
                                        ? 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]'
                                        : r.service_type === 'hotspot'
                                            ? 'bg-[#14C3D6]/15 text-[#0EA5B7] dark:text-[#22D3EE]'
                                            : 'bg-emerald-500/12 text-emerald-600 dark:text-emerald-400',
                                ]"
                            >
                                {{ r.service_type }}
                            </span>
                        </div>
                    </div>

                    <div v-else class="px-5 py-10 text-center text-xs text-slate-400">
                        Belum ada router NAS terdaftar.
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
