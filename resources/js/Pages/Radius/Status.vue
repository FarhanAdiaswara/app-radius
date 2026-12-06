<script setup>
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import {
    Activity,
    Check,
    CheckCircle2,
    Code2,
    Copy,
    Globe,
    Loader2,
    Search,
    Server,
    Wifi,
    XCircle,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppSelect from '../../Components/AppSelect.vue';
import { useToast } from '../../Composables/useToast';

const toast = useToast();

const sourceOptions = [
    { value: 'auto', label: 'Auto (RADIUS → Lokal)', description: 'Cek FreeRADIUS dulu, fallback ke MikroTik' },
    { value: 'radius', label: 'FreeRADIUS Saja', description: 'Ambil data langsung dari database RADIUS' },
    { value: 'local', label: 'MikroTik Lokal Saja', description: 'Query langsung ke API MikroTik' },
];

const props = defineProps({
    routers: { type: Array, default: () => [] },
    branding: { type: Object, default: () => ({ hotspot_name: 'HANS NETWORK', dns_name: 'hansnetwork.net' }) },
    baseUrl: { type: String, default: '' },
    initialQuery: { type: Object, default: () => ({ name: '', source: 'auto', router_id: null }) },
    initialResult: { type: Object, default: null },
});

const username = ref(props.initialQuery.name || '');
const source = ref(props.initialQuery.source || 'auto');
const routerId = ref(props.initialQuery.router_id || '');
const loading = ref(false);
const result = ref(props.initialResult);
const copiedKey = ref(null);

const cleanBaseUrl = computed(() => (props.baseUrl || window.location.origin).replace(/\/+$/, ''));

const extraQueryParams = computed(() => {
    const parts = [];
    if (source.value && source.value !== 'auto') {
        parts.push(`source=${encodeURIComponent(source.value)}`);
    }
    if (routerId.value) {
        parts.push(`router_id=${encodeURIComponent(routerId.value)}`);
    }
    return parts.length > 0 ? `&${parts.join('&')}` : '';
});

const iframeSnippet = computed(() => {
    return `// Pasang di status.html halaman login MikroTik (otomatis semua router)
var usrEl = document.getElementById('user');
var expEl = document.getElementById('exp');
if (usrEl && expEl) {
  var usr = usrEl.textContent.trim();
  expEl.src = "${cleanBaseUrl.value}/status?name=" + encodeURIComponent(usr)${extraQueryParams.value ? ` + "${extraQueryParams.value}"` : ''};
}`;
});

const jsonEndpointUrl = computed(() => {
    const sample = username.value.trim() || 'demo123';
    return `${cleanBaseUrl.value}/status?name=${encodeURIComponent(sample)}&format=json${extraQueryParams.value}`;
});

const formatBytes = (bytes) => {
    const val = Number(bytes || 0);
    if (val <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(val) / Math.log(1024)), units.length - 1);
    return `${(val / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 2)} ${units[i]}`;
};

const formatDuration = (sec) => {
    const total = Math.max(0, Math.floor(Number(sec || 0)));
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

const checkStatus = async () => {
    if (!username.value.trim()) return;
    loading.value = true;

    try {
        const params = new URLSearchParams({
            name: username.value.trim(),
            source: source.value,
            format: 'json',
        });
        if (routerId.value) params.set('router_id', String(routerId.value));

        const res = await fetch(`/status?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        });
        result.value = await res.json();
    } catch (e) {
        result.value = {
            ok: false,
            found: false,
            username: username.value.trim(),
            error: e.message || 'Gagal memeriksa status pelanggan.',
        };
    } finally {
        loading.value = false;
    }
};

const copyText = async (key, text) => {
    try {
        await navigator.clipboard.writeText(text);
        copiedKey.value = key;
        toast.success('Script / URL berhasil disalin ke clipboard.');
        setTimeout(() => {
            if (copiedKey.value === key) copiedKey.value = null;
        }, 2000);
    } catch {
        toast.error('Gagal menyalin ke clipboard.');
    }
};
</script>

<template>
    <Head title="Status Pelanggan &amp; Integrasi Login Page" />

    <AppLayout title="Status Pelanggan (RADIUS &amp; MikroTik)">
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
            <!-- Left: Live Status Checker -->
            <div class="xl:col-span-7 space-y-5">
                <div class="air-card p-6">
                    <div class="flex items-center gap-2.5 mb-4">
                        <div class="w-9 h-9 rounded-xl bg-indigo-500/15 text-indigo-500 flex items-center justify-center">
                            <Activity class="w-5 h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 dark:text-white">
                                Cek Masa Aktif &amp; Status Voucher / User
                            </h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Deteksi dinamis dari FreeRADIUS (<code class="font-mono">radcheck</code> / <code class="font-mono">radacct</code>) atau fallback lokal MikroTik.
                            </p>
                        </div>
                    </div>

                    <form class="grid grid-cols-1 sm:grid-cols-12 gap-3" @submit.prevent="checkStatus">
                        <div class="sm:col-span-7">
                            <label class="block text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1">
                                Username / Kode Voucher
                            </label>
                            <input
                                v-model="username"
                                type="text"
                                required
                                placeholder="Contoh: VC84920"
                                class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                            />
                        </div>

                        <div class="sm:col-span-5">
                            <label class="block text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1">
                                Sumber Data
                            </label>
                            <AppSelect
                                v-model="source"
                                :options="sourceOptions"
                                trigger-class="!py-2 !bg-slate-50 dark:!bg-slate-900"
                            />
                        </div>

                        <div class="sm:col-span-12 flex justify-end pt-1">
                            <button
                                type="submit"
                                :disabled="loading"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white disabled:opacity-60 cursor-pointer"
                            >
                                <Loader2 v-if="loading" class="w-4 h-4 animate-spin" />
                                <Search v-else class="w-4 h-4" />
                                <span>{{ loading ? 'Memeriksa...' : 'Cek Status Sekarang' }}</span>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Lookup Result Card -->
                <div
                    v-if="result"
                    class="air-card p-6 space-y-4"
                >
                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2.5">
                            <CheckCircle2 v-if="result.found" class="w-5 h-5 text-emerald-500" />
                            <XCircle v-else class="w-5 h-5 text-rose-500" />
                            <div>
                                <div class="text-sm font-bold text-slate-900 dark:text-white">
                                    {{ result.username }}
                                </div>
                                <div class="text-xs text-slate-500 dark:text-slate-400">
                                    {{ result.found ? `Ditemukan di sumber: ${result.source}` : 'User / voucher tidak ditemukan' }}
                                </div>
                            </div>
                        </div>

                        <span
                            :class="[
                                'px-2.5 py-1 rounded-full text-xs font-semibold',
                                result.is_online
                                    ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    : 'bg-slate-200 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
                            ]"
                        >
                            {{ result.is_online ? 'Sedang Online' : 'Offline' }}
                        </span>
                    </div>

                    <div
                        v-if="result.error"
                        class="rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/50 p-3 text-xs text-amber-800 dark:text-amber-300"
                    >
                        {{ result.error }}
                    </div>

                    <div v-if="result.found" class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-xs">
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">Expired / Masa Aktif</div>
                            <div class="font-bold text-indigo-600 dark:text-indigo-400 mt-1">{{ result.expired || '-' }}</div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">Profil / Group</div>
                            <div class="font-semibold text-slate-800 dark:text-slate-100 mt-1">{{ result.profile || '-' }}</div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">Rate Limit</div>
                            <div class="font-mono font-semibold text-slate-800 dark:text-slate-100 mt-1">{{ result.rate_limit || '-' }}</div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">IP Address</div>
                            <div class="font-mono text-slate-800 dark:text-slate-100 mt-1">{{ result.ip_address || '-' }}</div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">Uptime Sesi</div>
                            <div class="font-mono text-slate-800 dark:text-slate-100 mt-1">{{ result.is_online ? formatDuration(result.uptime_seconds) : '-' }}</div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-slate-900/80 border border-slate-200/70 dark:border-slate-800">
                            <div class="text-slate-400">Trafik (Up / Down)</div>
                            <div class="font-mono text-slate-800 dark:text-slate-100 mt-1">
                                {{ formatBytes(result.input_octets) }} / {{ formatBytes(result.output_octets) }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right: Embed Integration Guide for MikroTik Hotspot status.html -->
            <div class="xl:col-span-5 space-y-5">
                <div class="air-card p-6 space-y-4">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-cyan-500/15 text-cyan-500 flex items-center justify-center">
                            <Code2 class="w-5 h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 dark:text-white">
                                Integrasi Halaman Login MikroTik (`status.html`)
                            </h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Pengganti langsung <code class="font-mono">status/status.php</code> dari Mikhmon — mendukung iframe &amp; JSON CORS.
                            </p>
                        </div>
                    </div>

                    <!-- JS Iframe Snippet -->
                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Script Iframe (`status.html`)</span>
                            <button
                                type="button"
                                @click="copyText('iframe', iframeSnippet)"
                                class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer"
                            >
                                <Check v-if="copiedKey === 'iframe'" class="w-3.5 h-3.5" />
                                <Copy v-else class="w-3.5 h-3.5" />
                                {{ copiedKey === 'iframe' ? 'Tersalin!' : 'Salin Script' }}
                            </button>
                        </div>
                        <pre class="p-3.5 rounded-xl text-[11px] font-mono bg-slate-950 text-slate-200 overflow-x-auto border border-slate-800">{{ iframeSnippet }}</pre>
                    </div>

                    <!-- JSON API Endpoint -->
                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <span class="text-xs font-semibold text-slate-600 dark:text-slate-300 flex items-center gap-1.5">
                                <Globe class="w-3.5 h-3.5 text-emerald-500" />
                                Endpoint JSON Publik (CORS Aktif)
                            </span>
                            <button
                                type="button"
                                @click="copyText('json', jsonEndpointUrl)"
                                class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer"
                            >
                                <Check v-if="copiedKey === 'json'" class="w-3.5 h-3.5" />
                                <Copy v-else class="w-3.5 h-3.5" />
                                {{ copiedKey === 'json' ? 'Tersalin!' : 'Salin URL' }}
                            </button>
                        </div>
                        <div class="p-3 rounded-xl text-[11px] font-mono bg-slate-100 dark:bg-slate-900 text-slate-700 dark:text-slate-300 break-all border border-slate-200 dark:border-slate-800">
                            {{ jsonEndpointUrl }}
                        </div>
                    </div>

                    <div class="rounded-xl bg-indigo-50 dark:bg-indigo-950/40 border border-indigo-200/70 dark:border-indigo-900/70 p-3 text-xs text-indigo-800 dark:text-indigo-200 space-y-1">
                        <div class="font-semibold flex items-center gap-1.5">
                            <Wifi class="w-3.5 h-3.5" /> Parameter Opsional:
                        </div>
                        <ul class="list-disc list-inside space-y-0.5 text-[11px] opacity-90">
                            <li><code class="font-mono">source=auto|radius|local</code> — pilih sumber deteksi</li>
                            <li><code class="font-mono">theme=light|dark|transparent</code> — sesuaikan tema iframe</li>
                            <li><code class="font-mono">format=html|json</code> — output iframe atau JSON API</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
