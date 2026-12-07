<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowUpCircle,
    Check,
    CheckCircle2,
    Copy,
    ExternalLink,
    GitBranch,
    GitCommitHorizontal,
    History,
    Loader2,
    RefreshCw,
    ShieldCheck,
    Sparkles,
    Terminal,
    Wrench,
    Zap,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useToast } from '../../Composables/useToast';

const props = defineProps({
    currentVersion: { type: String, default: '1.0.0' },
    repoUrl: { type: String, default: '' },
    branch: { type: String, default: 'main' },
    commit: { type: String, default: '' },
    commitMessage: { type: String, default: '' },
    commitDate: { type: String, default: '' },
    recentCommits: { type: Array, default: () => [] },
    changelog: { type: Array, default: () => [] },
    checkResult: { type: Object, default: null },
    updateStatus: { type: Object, default: () => ({ status: 'idle', log: '' }) },
    canAutoUpdate: { type: Boolean, default: false },
    isLinux: { type: Boolean, default: false },
    installDir: { type: String, default: '' },
    manualUpdateCommand: { type: String, default: '' },
    sudoersSetupCommand: { type: String, default: '' },
});

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const activeTab = ref('changelog'); // 'changelog' | 'commits'
const checking = ref(false);
const triggering = ref(false);
const copiedKey = ref('');
const checkData = ref(props.checkResult);
const liveStatus = ref({ ...props.updateStatus });
let pollTimer = null;

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const isUpdating = computed(() => liveStatus.value?.status === 'running');
const hasUpdate = computed(() => Boolean(checkData.value?.has_update));

const formatDate = (iso) => {
    if (!iso) return '-';
    try {
        return new Date(iso).toLocaleString('id-ID', {
            dateStyle: 'medium',
            timeStyle: 'short',
        });
    } catch {
        return iso;
    }
};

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
            if (!ok) throw new Error('execCommand copy failed');
        }
        copiedKey.value = key;
        toast.success('Perintah berhasil disalin.');
        setTimeout(() => {
            if (copiedKey.value === key) copiedKey.value = '';
        }, 1800);
    } catch {
        toast.error('Gagal menyalin perintah.');
    }
};

const checkUpdates = async ({ silent = false } = {}) => {
    if (checking.value) return;
    checking.value = true;
    try {
        const res = await fetch('/radius/updates/check', {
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
            throw new Error(data.message || 'Gagal memeriksa pembaruan.');
        }
        checkData.value = data.result;
        if (!silent) {
            if (data.result?.error) {
                toast.warning(data.result.error);
            } else if (data.result?.has_update) {
                toast.info(`Tersedia ${data.result.behind_count} pembaruan baru di GitHub.`);
            } else {
                toast.success('Aplikasi sudah berada di versi terbaru!');
            }
        }
    } catch (err) {
        if (!silent) {
            toast.error(err.message || 'Gagal menghubungi GitHub.');
        }
    } finally {
        checking.value = false;
    }
};

const stopPolling = () => {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
};

const pollStatus = async () => {
    try {
        const res = await fetch('/radius/updates/status', {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) return;
        const data = await res.json();
        if (data?.status) {
            liveStatus.value = data.status;
            if (data.status.status === 'success') {
                stopPolling();
                toast.success('Update berhasil selesai! Memuat ulang halaman...');
                setTimeout(() => {
                    window.location.reload();
                }, 1500);
            } else if (data.status.status === 'failed') {
                stopPolling();
                toast.error(data.status.error || 'Proses update gagal.');
            }
        }
    } catch {
        // Temporary network blip while php8.3-fpm restarts — keep polling
    }
};

const startPolling = () => {
    stopPolling();
    pollTimer = setInterval(pollStatus, 2000);
};

const applyUpdate = async () => {
    const ok = await confirmDialog({
        title: 'Update Aplikasi Sekarang?',
        message:
            'Panel akan menarik pembaruan terbaru dari GitHub, menjalankan migrasi database, membangun aset frontend, dan me-restart layanan (php-fpm, caddy, reverb). Sesi mungkin jeda 3–5 detik saat restart.',
        detail: checkData.value?.has_update
            ? `${checkData.value.behind_count} commit baru (${props.commit || 'HEAD'} → ${checkData.value.remote_commit || 'main'})`
            : `Branch ${props.branch}`,
        confirmText: 'Ya, Update Sekarang',
        variant: 'primary',
    });

    if (!ok) return;

    triggering.value = true;
    try {
        const res = await fetch('/radius/updates/apply', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.started) {
            toast.warning(data.message || 'Auto-update belum dapat dijalankan.');
            return;
        }
        if (data.status) {
            liveStatus.value = data.status;
        }
        toast.info(data.message || 'Update dimulai...');
        startPolling();
    } catch (err) {
        toast.error(err.message || 'Gagal memulai proses update.');
    } finally {
        triggering.value = false;
    }
};

const sectionStyle = (title) => {
    const lower = String(title || '').toLowerCase();
    if (lower.includes('fitur')) {
        return {
            icon: Sparkles,
            badge: 'bg-cyan-500/12 text-cyan-700 dark:text-cyan-300 border-cyan-500/20',
        };
    }
    if (lower.includes('keamanan') || lower.includes('security')) {
        return {
            icon: ShieldCheck,
            badge: 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300 border-emerald-500/20',
        };
    }
    if (lower.includes('optimasi') || lower.includes('perf')) {
        return {
            icon: Zap,
            badge: 'bg-amber-500/12 text-amber-700 dark:text-amber-300 border-amber-500/20',
        };
    }
    return {
        icon: Wrench,
        badge: 'bg-violet-500/12 text-violet-700 dark:text-violet-300 border-violet-500/20',
    };
};

// Safely highlight **bold** and `code` inside trusted CHANGELOG.md strings without v-html
const parseSegments = (text) => {
    const tokens = [];
    const regex = /(\*\*[^*]+\*\*|`[^`]+`)/g;
    let last = 0;
    let m;
    while ((m = regex.exec(text)) !== null) {
        if (m.index > last) {
            tokens.push({ type: 'text', value: text.slice(last, m.index) });
        }
        const raw = m[0];
        if (raw.startsWith('**')) {
            tokens.push({ type: 'bold', value: raw.slice(2, -2) });
        } else {
            tokens.push({ type: 'code', value: raw.slice(1, -1) });
        }
        last = m.index + raw.length;
    }
    if (last < text.length) {
        tokens.push({ type: 'text', value: text.slice(last) });
    }
    return tokens;
};

onMounted(() => {
    if (isUpdating.value) {
        startPolling();
    } else if (!checkData.value) {
        checkUpdates({ silent: true });
    }
});

onBeforeUnmount(() => {
    stopPolling();
});
</script>

<template>
    <Head title="Changelog & Update" />

    <AppLayout title="Changelog & Update">
        <div class="space-y-6">
            <!-- Hero Version & Update Action Card -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-6 shadow-xs">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-5">
                    <div class="flex items-start gap-4">
                        <div class="w-12 h-12 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#14C3D6] text-white flex items-center justify-center shrink-0 shadow-md shadow-[#562FD6]/25">
                            <History class="w-6 h-6" />
                        </div>
                        <div class="space-y-1.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h1 class="text-lg font-extrabold text-slate-900 dark:text-white">
                                    RadiusOps v{{ currentVersion }}
                                </h1>
                                <span
                                    v-if="hasUpdate"
                                    class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-500/15 text-amber-700 dark:text-amber-300"
                                >
                                    <ArrowUpCircle class="w-3.5 h-3.5" />
                                    {{ checkData.behind_count }} Update Tersedia
                                </span>
                                <span
                                    v-else-if="checkData && !checkData.error"
                                    class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300"
                                >
                                    <CheckCircle2 class="w-3.5 h-3.5" />
                                    Versi Terbaru
                                </span>
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
                                <span class="inline-flex items-center gap-1 font-mono">
                                    <GitBranch class="w-3.5 h-3.5 text-[#562FD6] dark:text-[#A78BFA]" />
                                    {{ branch }}
                                </span>
                                <span v-if="commit" class="inline-flex items-center gap-1 font-mono">
                                    <GitCommitHorizontal class="w-3.5 h-3.5 text-[#14C3D6]" />
                                    {{ commit }}
                                </span>
                                <span v-if="commitDate">Update terakhir: {{ formatDate(commitDate) }}</span>
                                <a
                                    v-if="repoUrl"
                                    :href="repoUrl"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 text-[#562FD6] dark:text-[#A78BFA] hover:underline font-medium"
                                >
                                    GitHub <ExternalLink class="w-3 h-3" />
                                </a>
                            </div>

                            <p v-if="commitMessage" class="text-xs text-slate-600 dark:text-slate-300">
                                Commit terpasang: <span class="font-medium">{{ commitMessage }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                        <button
                            type="button"
                            :disabled="checking || isUpdating"
                            @click="checkUpdates()"
                            class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427] text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 disabled:opacity-50 transition-colors cursor-pointer"
                        >
                            <Loader2 v-if="checking" class="w-4 h-4 animate-spin" />
                            <RefreshCw v-else class="w-4 h-4" />
                            <span>{{ checking ? 'Memeriksa...' : 'Cek Update' }}</span>
                        </button>

                        <button
                            v-if="hasUpdate || isUpdating"
                            type="button"
                            :disabled="triggering || isUpdating"
                            @click="applyUpdate"
                            class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#14C3D6] hover:brightness-105 shadow-md shadow-[#562FD6]/25 disabled:opacity-50 transition-all cursor-pointer"
                        >
                            <Loader2 v-if="triggering || isUpdating" class="w-4 h-4 animate-spin" />
                            <ArrowUpCircle v-else class="w-4 h-4" />
                            <span>{{ isUpdating ? 'Sedang Update...' : 'Update Sekarang' }}</span>
                        </button>
                    </div>
                </div>

                <!-- Incoming Commits Box -->
                <div
                    v-if="hasUpdate && checkData?.incoming_commits?.length"
                    class="mt-5 rounded-xl bg-amber-500/[0.07] border border-amber-500/30 p-4 space-y-2.5"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="text-xs font-bold text-amber-800 dark:text-amber-300">
                            Pembaruan Masuk dari GitHub ({{ checkData.incoming_commits.length }} commit):
                        </div>
                        <span class="text-[11px] font-mono text-amber-700/80 dark:text-amber-300/80">
                            {{ checkData.local_commit }} → {{ checkData.remote_commit }}
                        </span>
                    </div>
                    <ul class="space-y-1.5 text-xs">
                        <li
                            v-for="c in checkData.incoming_commits"
                            :key="c.hash"
                            class="flex items-start gap-2 text-slate-700 dark:text-slate-200"
                        >
                            <code class="px-1.5 py-0.5 rounded bg-amber-500/15 font-mono text-[10.5px] text-amber-800 dark:text-amber-200 shrink-0">{{ c.hash }}</code>
                            <span class="flex-1">{{ c.message }}</span>
                        </li>
                    </ul>
                </div>

                <!-- Live Update Progress (shown only while running or if failed; hidden once completed) -->
                <div
                    v-if="liveStatus && (liveStatus.status === 'running' || liveStatus.status === 'failed')"
                    class="mt-5 rounded-xl border overflow-hidden"
                    :class="
                        liveStatus.status === 'failed'
                            ? 'border-rose-500/35 bg-rose-500/5'
                            : 'border-[#562FD6]/35 bg-[#562FD6]/5'
                    "
                >
                    <div class="px-4 py-3 flex items-center justify-between gap-3 border-b border-slate-200/60 dark:border-slate-800">
                        <div class="flex items-center gap-2 text-xs font-bold">
                            <Loader2 v-if="liveStatus.status === 'running'" class="w-4 h-4 text-[#562FD6] animate-spin" />
                            <AlertTriangle v-else class="w-4 h-4 text-rose-500" />
                            <span class="text-slate-900 dark:text-white">{{ liveStatus.step || liveStatus.status }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span v-if="liveStatus.started_at" class="text-[11px] text-slate-400">
                                {{ formatDate(liveStatus.finished_at || liveStatus.started_at) }}
                            </span>
                            <button
                                v-if="liveStatus.status === 'failed'"
                                type="button"
                                @click="liveStatus = { status: 'idle', log: '' }"
                                class="text-[11px] font-semibold text-rose-500 hover:underline cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>
                    </div>
                    <pre
                        v-if="liveStatus.log"
                        class="p-4 bg-[#0b1021] text-emerald-300/95 font-mono text-[11px] leading-relaxed max-h-64 overflow-y-auto whitespace-pre-wrap"
                    >{{ liveStatus.log }}</pre>
                </div>

                <!-- Helper card if sudoers not yet enabled on existing VM or on Windows local -->
                <div
                    v-if="!canAutoUpdate"
                    class="mt-5 rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 p-4 space-y-3"
                >
                    <div class="flex items-start gap-2.5 text-xs">
                        <Terminal class="w-4 h-4 text-[#562FD6] dark:text-[#A78BFA] shrink-0 mt-0.5" />
                        <div class="space-y-1">
                            <div class="font-bold text-slate-800 dark:text-slate-100">
                                {{ isLinux ? 'Aktifkan Update 1-Klik di VM Ini (Cukup Sekali)' : 'Mode Lokal (Windows) — Update Manual' }}
                            </div>
                            <p class="text-[11.5px] text-slate-500 dark:text-slate-400">
                                {{
                                    isLinux
                                        ? 'VM yang diinstall sebelum versi v1.4.0 perlu menambahkan izin sudoers terbatas sekali saja agar tombol "Update Sekarang" di web bisa menjalankan update.sh.'
                                        : 'Tombol Update Sekarang aktif otomatis di server Linux (Ubuntu/Debian). Anda juga bisa menjalankan update manual di server VM lewat perintah di bawah.'
                                }}
                            </p>
                        </div>
                    </div>

                    <div v-if="isLinux" class="space-y-1.5">
                        <div class="text-[11px] font-semibold text-slate-500 dark:text-slate-400">1. Aktifkan izin auto-update via SSH (sekali saja):</div>
                        <div class="flex items-center gap-2">
                            <code class="flex-1 px-3 py-2 rounded-lg bg-[#0b1021] text-cyan-300 font-mono text-[11px] overflow-x-auto">{{ sudoersSetupCommand }}</code>
                            <button
                                type="button"
                                @click="copyText(sudoersSetupCommand, 'sudoers')"
                                class="p-2 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 cursor-pointer shrink-0"
                                title="Salin perintah"
                            >
                                <Check v-if="copiedKey === 'sudoers'" class="w-4 h-4 text-emerald-500" />
                                <Copy v-else class="w-4 h-4" />
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <div class="text-[11px] font-semibold text-slate-500 dark:text-slate-400">
                            {{ isLinux ? 'Atau jalankan update manual 1 baris di SSH:' : 'Perintah update 1 baris di server Ubuntu/Debian:' }}
                        </div>
                        <div class="flex items-center gap-2">
                            <code class="flex-1 px-3 py-2 rounded-lg bg-[#0b1021] text-emerald-300 font-mono text-[11px] overflow-x-auto">{{ isLinux ? manualUpdateCommand : 'sudo bash /var/www/app-radius/update.sh' }}</code>
                            <button
                                type="button"
                                @click="copyText(isLinux ? manualUpdateCommand : 'sudo bash /var/www/app-radius/update.sh', 'manual')"
                                class="p-2 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 cursor-pointer shrink-0"
                                title="Salin perintah"
                            >
                                <Check v-if="copiedKey === 'manual'" class="w-4 h-4 text-emerald-500" />
                                <Copy v-else class="w-4 h-4" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabs: Changelog vs Recent Git Commits -->
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    @click="activeTab = 'changelog'"
                    :class="[
                        'px-4 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer',
                        activeTab === 'changelog'
                            ? 'bg-[#562FD6] text-white shadow-sm shadow-[#562FD6]/30'
                            : 'bg-white dark:bg-[#141a33] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800',
                    ]"
                >
                    Riwayat Versi (Changelog)
                </button>
                <button
                    type="button"
                    @click="activeTab = 'commits'"
                    :class="[
                        'px-4 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer',
                        activeTab === 'commits'
                            ? 'bg-[#562FD6] text-white shadow-sm shadow-[#562FD6]/30'
                            : 'bg-white dark:bg-[#141a33] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800',
                    ]"
                >
                    Commit Git Terbaru ({{ recentCommits.length }})
                </button>
            </div>

            <!-- Changelog Timeline -->
            <div v-if="activeTab === 'changelog'" class="space-y-4">
                <div
                    v-for="(rel, idx) in changelog"
                    :key="rel.version"
                    class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-5 shadow-xs space-y-4"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-slate-100 dark:border-slate-800">
                        <div class="flex items-center gap-2.5">
                            <span class="px-3 py-1 rounded-xl text-xs font-extrabold bg-gradient-to-r from-[#562FD6] to-[#14C3D6] text-white">
                                v{{ rel.version }}
                            </span>
                            <span
                                v-if="idx === 0"
                                class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-500/15 text-emerald-600 dark:text-emerald-300"
                            >
                                Terpasang
                            </span>
                        </div>
                        <span class="text-xs font-medium text-slate-400">{{ rel.date }}</span>
                    </div>

                    <div class="space-y-3.5">
                        <div v-for="sec in rel.sections" :key="sec.title" class="space-y-2">
                            <div
                                :class="[
                                    'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-lg border text-[11px] font-bold',
                                    sectionStyle(sec.title).badge,
                                ]"
                            >
                                <component :is="sectionStyle(sec.title).icon" class="w-3.5 h-3.5" />
                                <span>{{ sec.title }}</span>
                            </div>

                            <ul class="space-y-1.5 pl-4 list-disc text-xs text-slate-600 dark:text-slate-300 leading-relaxed">
                                <li v-for="(item, i) in sec.items" :key="i">
                                    <template v-for="(seg, sIdx) in parseSegments(item)" :key="sIdx">
                                        <strong v-if="seg.type === 'bold'" class="font-semibold text-slate-900 dark:text-white">{{ seg.value }}</strong>
                                        <code v-else-if="seg.type === 'code'" class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[11px] text-[#562FD6] dark:text-[#A78BFA]">{{ seg.value }}</code>
                                        <span v-else>{{ seg.value }}</span>
                                    </template>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Git Commits Table -->
            <div
                v-else
                class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 overflow-hidden shadow-xs"
            >
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 dark:bg-[#0e1427] text-[10.5px] uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-bold w-28">Commit</th>
                                <th class="px-4 py-3 font-bold">Deskripsi Perubahan</th>
                                <th class="px-4 py-3 font-bold w-44 text-right">Waktu</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="c in recentCommits"
                                :key="c.hash"
                                class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 transition-colors"
                            >
                                <td class="px-4 py-3">
                                    <code class="px-2 py-0.5 rounded-lg bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] font-mono text-[11px] font-bold">
                                        {{ c.hash }}
                                    </code>
                                </td>
                                <td class="px-4 py-3 font-medium text-slate-800 dark:text-slate-200">
                                    {{ c.message }}
                                </td>
                                <td class="px-4 py-3 text-right text-slate-400 whitespace-nowrap">
                                    {{ formatDate(c.date) }}
                                </td>
                            </tr>
                            <tr v-if="!recentCommits.length">
                                <td colspan="3" class="px-4 py-8 text-center text-slate-400">
                                    Riwayat commit Git tidak tersedia di environment ini.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
