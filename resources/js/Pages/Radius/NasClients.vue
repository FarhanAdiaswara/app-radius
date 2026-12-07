<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    CloudOff,
    Edit3,
    Eye,
    EyeOff,
    KeyRound,
    Loader2,
    Plus,
    Radio,
    Save,
    Search,
    Server,
    Shield,
    Trash2,
    Wifi,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';

const { confirm: confirmDialog } = useConfirm();

const props = defineProps({
    routers: { type: Array, default: () => [] },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    defaultRadiusServerIp: { type: String, default: '' },
});

const search = ref('');
const showModal = ref(false);
const editingRouter = ref(null);
const showApiPassword = ref(false);
const showRadiusSecret = ref(true);

// API Test & Profile Preview Modal
const testingId = ref(null);
const testResultModal = ref(null);

// Push RADIUS to MikroTik Modal
const setupRadiusRouter = ref(null);
const setupRadiusForm = useForm({
    radius_server_ip: props.defaultRadiusServerIp || '',
});

// Unified Router + NAS Form
const form = useForm({
    name: '',
    host: '',
    port: 8728,
    username: 'admin',
    password: '',
    timeout: 5,
    use_ssl: false,
    radius_secret: 'testing123',
    coa_port: 3799,
    service_type: 'both',
    description: '',
    is_active: true,
    configure_mikrotik_radius: false,
    radius_server_ip: props.defaultRadiusServerIp || '',
});

watch(
    () => form.port,
    (newPort) => {
        if (Number(newPort) === 8729) form.use_ssl = true;
        else if (Number(newPort) === 8728) form.use_ssl = false;
    }
);

const filteredRouters = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.routers;
    return props.routers.filter(
        (r) =>
            (r.name || '').toLowerCase().includes(q) ||
            (r.host || '').toLowerCase().includes(q) ||
            (r.description || '').toLowerCase().includes(q)
    );
});

const {
    currentPage,
    perPage,
    paginatedItems: paginatedRouters,
} = useTablePagination('nas-clients', filteredRouters, {
    defaultPerPage: 10,
    resetOn: [search],
});

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const openAddModal = () => {
    editingRouter.value = null;
    showApiPassword.value = false;
    showRadiusSecret.value = true;
    form.reset();
    form.clearErrors();
    form.port = 8728;
    form.timeout = 5;
    form.use_ssl = false;
    form.radius_secret = 'testing123';
    form.coa_port = 3799;
    form.service_type = 'both';
    form.is_active = true;
    form.configure_mikrotik_radius = false;
    form.radius_server_ip = props.defaultRadiusServerIp || '';
    showModal.value = true;
};

const openEditModal = (r) => {
    editingRouter.value = r;
    showApiPassword.value = false;
    showRadiusSecret.value = true;
    form.clearErrors();
    form.name = r.name;
    form.host = r.host;
    form.port = Number(r.port || 8728);
    form.username = r.username || 'admin';
    form.password = '';
    form.timeout = Number(r.timeout || 5);
    form.use_ssl = Boolean(r.use_ssl);
    form.radius_secret = r.radius_secret || '';
    form.coa_port = Number(r.coa_port || 3799);
    form.service_type = r.service_type || 'both';
    form.description = r.description || '';
    form.is_active = Boolean(r.is_active);
    form.configure_mikrotik_radius = Boolean(r.configure_mikrotik_radius);
    form.radius_server_ip = r.radius_server_ip || props.defaultRadiusServerIp || '';
    showModal.value = true;
};

const submitForm = () => {
    if (editingRouter.value) {
        form.put(`/radius/nas/${editingRouter.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/radius/nas', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const deleteRouter = async (r) => {
    const ok = await confirmDialog({
        title: 'Hapus Router & NAS?',
        message: 'Router & NAS di FreeRADIUS akan dihapus, profil sistem (rad-hs-* / rad-pppoe-*) dibersihkan, serta pengaturan RADIUS di MikroTik (/radius client, Incoming, Hotspot & PPP AAA use-radius) dikembalikan ke pengaturan awal.',
        detail: `${r.name} (${r.host}:${r.port})`,
        confirmText: 'Ya, Hapus',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/nas/${r.id}`, { preserveScroll: true });
};

const syncToNas = (r) => {
    router.post(`/radius/nas/sync-router/${r.id}`, {}, { preserveScroll: true });
};

const testMikrotikApi = async (r) => {
    testingId.value = r.id;
    try {
        const res = await fetch(`/radius/nas/${r.id}/test`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        testResultModal.value = { router: r, ...data };
    } catch (e) {
        testResultModal.value = {
            router: r,
            status: { connected: false, error: e.message || 'Gagal menguji koneksi.' },
            profiles: [],
            profiles_count: 0,
        };
    } finally {
        testingId.value = null;
    }
};

const openSetupRadiusModal = (r) => {
    setupRadiusRouter.value = r;
    setupRadiusForm.clearErrors();
    setupRadiusForm.radius_server_ip = r.radius_server_ip || props.defaultRadiusServerIp || '';
};

const submitSetupRadius = () => {
    if (!setupRadiusRouter.value) return;
    setupRadiusForm.post(`/radius/nas/${setupRadiusRouter.value.id}/configure-mikrotik`, {
        preserveScroll: true,
        onSuccess: () => {
            setupRadiusRouter.value = null;
        },
    });
};

const inputBaseClass =
    'w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 dark:placeholder:text-slate-500 transition-all focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20';

const serviceTypeOptions = [
    { value: 'both', label: 'Hotspot & PPPoE', description: 'Aktif untuk Hotspot & PPPoE' },
    { value: 'hotspot', label: 'Hotspot', description: 'Khusus voucher & login Hotspot' },
    { value: 'pppoe', label: 'PPPoE', description: 'Khusus dial-up rumahan PPPoE' },
];
</script>

<template>
    <Head title="Router &amp; NAS Clients" />

    <AppLayout title="Router MikroTik &amp; NAS Clients">
        <div class="space-y-4">
            <!-- Warning if FreeRADIUS DB offline -->
            <div
                v-if="!radiusConnected"
                class="rounded-2xl border border-amber-200 dark:border-amber-800/80 bg-amber-50/90 dark:bg-amber-950/40 px-4 py-3 flex items-start gap-3 text-xs text-amber-800 dark:text-amber-300"
            >
                <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5 text-amber-500" />
                <div>
                    <span class="font-bold">Database FreeRADIUS (<code class="font-mono">radius</code>) belum terhubung:</span>
                    {{ radiusError }} — Data router tetap tersimpan di database utama dan dapat disinkronkan ke tabel <code class="font-mono">nas</code> kapan saja.
                </div>
            </div>

            <!-- Unified Router & NAS Table -->
            <div class="air-card overflow-hidden">
                <div class="px-6 py-5 border-b border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA] flex items-center justify-center">
                            <Server class="w-4 h-4" />
                        </div>
                        <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                            Daftar Router &amp; NAS ({{ filteredRouters.length }})
                        </h2>
                    </div>

                    <button
                        type="button"
                        @click="openAddModal"
                        class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-2xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-lg shadow-[#562FD6]/25 transition-all cursor-pointer"
                    >
                        <Plus class="w-4 h-4" />
                        <span>Tambah Router &amp; NAS</span>
                    </button>
                </div>

                <!-- Search -->
                <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800/70">
                    <div class="relative max-w-xs">
                        <Search class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            v-model="search"
                            type="text"
                            placeholder="Cari nama / IP router..."
                            class="w-full pl-8 pr-3 py-1.5 rounded-xl text-xs border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#1a2238] text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                        />
                    </div>
                </div>

                <!-- Table -->
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs whitespace-nowrap">
                        <thead class="bg-slate-50 dark:bg-[#0e1528] text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                            <tr>
                                <th class="px-4 py-3 font-semibold text-center w-24">Action</th>
                                <th class="px-4 py-3 font-semibold">Nama Router / NAS</th>
                                <th class="px-4 py-3 font-semibold">IP Router &amp; API Port</th>
                                <th class="px-4 py-3 font-semibold">RADIUS Secret / CoA</th>
                                <th class="px-4 py-3 font-semibold">Layanan</th>
                                <th class="px-4 py-3 font-semibold text-center">Status NAS</th>
                                <th class="px-4 py-3 font-semibold text-right">Aksi MikroTik API</th>
                            </tr>
                        </thead>

                        <tbody v-if="paginatedRouters.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <tr v-for="r in paginatedRouters" :key="r.id" class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        <button type="button" @click="openEditModal(r)" class="p-1 rounded-lg text-indigo-500 hover:bg-indigo-500/15 cursor-pointer" title="Edit Router & NAS">
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </button>
                                        <button type="button" @click="deleteRouter(r)" class="p-1 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer" title="Hapus Router & NAS">
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>

                                <td class="px-4 py-3">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ r.name }}</div>
                                    <div v-if="r.description" class="text-[11px] text-slate-400 truncate max-w-[220px]">{{ r.description }}</div>
                                </td>

                                <td class="px-4 py-3 font-mono">
                                    <div class="font-semibold text-slate-800 dark:text-slate-100">{{ r.host }}:{{ r.port }}{{ r.use_ssl ? ' (SSL)' : '' }}</div>
                                    <div class="text-[10px] text-slate-400">API user: {{ r.username }}</div>
                                </td>

                                <td class="px-4 py-3 font-mono">
                                    <div class="text-slate-700 dark:text-slate-200">{{ r.radius_secret_masked }}</div>
                                    <div class="text-[10px] text-slate-400">CoA Port: {{ r.coa_port }}</div>
                                </td>

                                <td class="px-4 py-3">
                                    <span class="px-2 py-0.5 rounded-md text-[11px] font-semibold bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 uppercase">
                                        {{ r.service_type }}
                                    </span>
                                </td>

                                <td class="px-4 py-3 text-center">
                                    <span
                                        v-if="r.nas_synced"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
                                    >
                                        <CheckCircle2 class="w-3 h-3" /> Synced NAS
                                    </span>
                                    <button
                                        v-else
                                        type="button"
                                        :disabled="!radiusConnected"
                                        @click="syncToNas(r)"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-600 dark:text-amber-300 hover:bg-amber-500/25 disabled:opacity-50 cursor-pointer"
                                        title="Klik untuk sinkronkan ke tabel nas FreeRADIUS"
                                    >
                                        <CloudOff class="w-3 h-3" /> Sync NAS
                                    </button>
                                </td>

                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button
                                            type="button"
                                            :disabled="testingId === r.id"
                                            @click="testMikrotikApi(r)"
                                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-semibold border border-cyan-500/30 bg-cyan-500/10 hover:bg-cyan-500/20 text-cyan-700 dark:text-cyan-300 cursor-pointer"
                                            title="Cek API & ambil daftar Hotspot Profile MikroTik"
                                        >
                                            <Loader2 v-if="testingId === r.id" class="w-3 h-3 animate-spin" />
                                            <Wifi v-else class="w-3 h-3" />
                                            <span>Cek Profile</span>
                                        </button>

                                        <button
                                            type="button"
                                            @click="openSetupRadiusModal(r)"
                                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-indigo-600/15 hover:bg-indigo-600 hover:text-white text-indigo-600 dark:text-indigo-300 transition-colors cursor-pointer"
                                            title="Tambahkan /radius client & CoA langsung ke MikroTik"
                                        >
                                            <Radio class="w-3 h-3" />
                                            <span>Tambah RADIUS</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>

                        <tbody v-else>
                            <tr>
                                <td colspan="7" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                    Belum ada Router &amp; NAS terdaftar. Klik <strong>+ Tambah Router &amp; NAS</strong>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <TablePagination
                    v-model:page="currentPage"
                    v-model:per-page="perPage"
                    :total="filteredRouters.length"
                />
            </div>
        </div>

        <!-- Unified Add / Edit Router + NAS Modal -->
        <AppModal
            :show="showModal"
            max-width="2xl"
            :title="editingRouter ? 'Edit Router MikroTik & NAS' : 'Tambah Router MikroTik & NAS'"
            :subtitle="editingRouter ? `Perbarui kredensial API dan pengaturan NAS untuk ${editingRouter.name}` : 'Atur koneksi MikroTik API serta konfigurasi client FreeRADIUS'"
            icon-bg="bg-gradient-to-br from-[#562FD6]/15 to-[#14C3D6]/15 text-[#4A24B7] dark:text-[#A78BFA]"
            @close="showModal = false"
        >
            <template #icon>
                <Server class="w-5 h-5" />
            </template>

            <form id="router-nas-form" class="space-y-4 sm:space-y-5" @submit.prevent="submitForm">
                <!-- Section 1: MikroTik API -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/90 bg-slate-50/70 dark:bg-[#0e1427]/70 p-4 sm:p-5 space-y-4">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <span class="w-6 h-6 rounded-lg bg-[#4A24B7]/12 text-[#4A24B7] dark:text-[#A78BFA] text-xs font-bold flex items-center justify-center">
                                1
                            </span>
                            <div class="text-xs font-bold uppercase tracking-wider text-[#1B1642] dark:text-slate-100">
                                Koneksi MikroTik API
                            </div>
                        </div>
                        <span class="text-[11px] text-slate-400 dark:text-slate-500 hidden sm:inline">
                            Ambil Profile &amp; Push RADIUS
                        </span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                        <div class="sm:col-span-12">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Nama Router / NAS Shortname <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="form.name"
                                type="text"
                                required
                                placeholder="Contoh: BNG-01 atau MikroTik-Core-01"
                                :class="inputBaseClass"
                            />
                            <p v-if="form.errors.name" class="text-xs text-rose-500 mt-1">{{ form.errors.name }}</p>
                        </div>

                        <div class="sm:col-span-6">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                IP / Host MikroTik (NAS IP) <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="form.host"
                                type="text"
                                required
                                placeholder="192.168.88.1"
                                :class="[inputBaseClass, 'font-mono']"
                            />
                            <p v-if="form.errors.host" class="text-xs text-rose-500 mt-1">{{ form.errors.host }}</p>
                        </div>

                        <div class="grid grid-cols-2 gap-3 sm:col-span-6">
                            <div>
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                    Port API <span class="text-rose-500">*</span>
                                </label>
                                <input
                                    v-model.number="form.port"
                                    type="number"
                                    min="1"
                                    max="65535"
                                    required
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                                <p v-if="form.errors.port" class="text-xs text-rose-500 mt-1">{{ form.errors.port }}</p>
                            </div>

                            <div>
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                    Timeout (dtk) <span class="text-rose-500">*</span>
                                </label>
                                <input
                                    v-model.number="form.timeout"
                                    type="number"
                                    min="1"
                                    max="30"
                                    required
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                            </div>
                        </div>

                        <div class="sm:col-span-6">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Username API <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="form.username"
                                type="text"
                                required
                                placeholder="admin"
                                :class="inputBaseClass"
                            />
                            <p v-if="form.errors.username" class="text-xs text-rose-500 mt-1">{{ form.errors.username }}</p>
                        </div>

                        <div class="sm:col-span-6">
                            <label class="flex items-center justify-between text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                <span>Password API <span v-if="!editingRouter" class="text-rose-500">*</span></span>
                                <span v-if="editingRouter" class="text-[11px] font-normal text-slate-400">Kosongkan jika tetap</span>
                            </label>
                            <div class="relative">
                                <input
                                    v-model="form.password"
                                    :type="showApiPassword ? 'text' : 'password'"
                                    :required="!editingRouter"
                                    :placeholder="editingRouter ? '•••••••• (tidak berubah)' : 'Masukkan password API'"
                                    :class="[inputBaseClass, 'pr-10']"
                                />
                                <button
                                    type="button"
                                    @click="showApiPassword = !showApiPassword"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                    :title="showApiPassword ? 'Sembunyikan password' : 'Tampilkan password'"
                                >
                                    <EyeOff v-if="showApiPassword" class="w-4 h-4" />
                                    <Eye v-else class="w-4 h-4" />
                                </button>
                            </div>
                            <p v-if="form.errors.password" class="text-xs text-rose-500 mt-1">{{ form.errors.password }}</p>
                        </div>
                    </div>
                </div>

                <!-- Section 2: FreeRADIUS NAS -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/90 bg-slate-50/70 dark:bg-[#0e1427]/70 p-4 sm:p-5 space-y-4">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <span class="w-6 h-6 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-xs font-bold flex items-center justify-center">
                                2
                            </span>
                            <div class="text-xs font-bold uppercase tracking-wider text-[#1B1642] dark:text-slate-100">
                                Konfigurasi FreeRADIUS NAS
                            </div>
                        </div>
                        <span class="px-2 py-0.5 rounded-md text-[11px] font-mono font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                            tabel nas
                        </span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5 items-start">
                        <div class="sm:col-span-6">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                RADIUS Secret <span class="text-rose-500">*</span>
                            </label>
                            <div class="relative">
                                <KeyRound class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                <input
                                    v-model="form.radius_secret"
                                    :type="showRadiusSecret ? 'text' : 'password'"
                                    required
                                    placeholder="testing123"
                                    :class="[inputBaseClass, 'font-mono pl-9 pr-10']"
                                />
                                <button
                                    type="button"
                                    @click="showRadiusSecret = !showRadiusSecret"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                    :title="showRadiusSecret ? 'Sembunyikan secret' : 'Tampilkan secret'"
                                >
                                    <EyeOff v-if="showRadiusSecret" class="w-4 h-4" />
                                    <Eye v-else class="w-4 h-4" />
                                </button>
                            </div>
                            <p v-if="form.errors.radius_secret" class="text-xs text-rose-500 mt-1">{{ form.errors.radius_secret }}</p>
                        </div>

                        <div class="grid grid-cols-2 gap-3 sm:col-span-6">
                            <div>
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                    CoA Port <span class="text-rose-500">*</span>
                                </label>
                                <input
                                    v-model.number="form.coa_port"
                                    type="number"
                                    min="1"
                                    max="65535"
                                    required
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                                <p v-if="form.errors.coa_port" class="text-xs text-rose-500 mt-1">{{ form.errors.coa_port }}</p>
                            </div>

                            <div>
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                    Layanan <span class="text-rose-500">*</span>
                                </label>
                                <AppSelect
                                    v-model="form.service_type"
                                    :options="serviceTypeOptions"
                                    :menu-min-width="220"
                                />
                            </div>
                        </div>

                        <div class="sm:col-span-12">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Deskripsi <span class="font-normal text-slate-400">(Opsional)</span>
                            </label>
                            <input
                                v-model="form.description"
                                type="text"
                                placeholder="Lokasi atau catatan router"
                                :class="inputBaseClass"
                            />
                        </div>
                    </div>

                    <!-- Auto-Configure /radius on MikroTik -->
                    <div
                        class="rounded-xl border transition-all p-3.5 space-y-3"
                        :class="
                            form.configure_mikrotik_radius
                                ? 'border-[#562FD6]/40 bg-[#562FD6]/[0.05] dark:bg-[#562FD6]/10'
                                : 'border-slate-200 dark:border-slate-800 bg-white dark:bg-[#141c33]'
                        "
                    >
                        <label class="flex items-start gap-3 cursor-pointer select-none">
                            <input
                                v-model="form.configure_mikrotik_radius"
                                type="checkbox"
                                class="mt-0.5 w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] focus:ring-[#562FD6]/30 cursor-pointer shrink-0"
                            />
                            <div class="space-y-1">
                                <div class="text-xs font-semibold text-slate-800 dark:text-slate-100 leading-snug">
                                    Sekalian tambahkan &amp; aktifkan RADIUS di MikroTik via API
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                                    <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[10px]">/radius</code>
                                    <span>+</span>
                                    <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[10px]">CoA</code>
                                    <template v-if="form.service_type === 'hotspot' || form.service_type === 'both'">
                                        <span>+</span>
                                        <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[10px]">Hotspot use-radius</code>
                                    </template>
                                    <template v-if="form.service_type === 'pppoe' || form.service_type === 'both'">
                                        <span>+</span>
                                        <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[10px]">PPPoE use-radius</code>
                                    </template>
                                </div>
                            </div>
                        </label>

                        <div v-if="form.configure_mikrotik_radius" class="pt-2 border-t border-[#562FD6]/15 dark:border-[#562FD6]/25">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                IP Server FreeRADIUS <span class="font-normal text-slate-400">(tujuan dari MikroTik)</span> <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="form.radius_server_ip"
                                type="text"
                                :required="form.configure_mikrotik_radius"
                                placeholder="Contoh: 192.168.201.27"
                                :class="[inputBaseClass, 'font-mono']"
                            />
                            <p v-if="form.errors.radius_server_ip" class="text-xs text-rose-500 mt-1">{{ form.errors.radius_server_ip }}</p>
                        </div>
                    </div>
                </div>

                <!-- Status & SSL Options -->
                <div class="grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2.5 sm:gap-3">
                    <label
                        class="inline-flex items-center justify-center sm:justify-start gap-2 px-3.5 py-2.5 sm:py-2 rounded-xl border text-xs font-semibold cursor-pointer select-none transition-colors"
                        :class="
                            form.use_ssl
                                ? 'border-[#562FD6]/40 bg-[#562FD6]/10 text-[#4A24B7] dark:text-[#A78BFA]'
                                : 'border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-[#0e1427] text-slate-600 dark:text-slate-300'
                        "
                    >
                        <input
                            v-model="form.use_ssl"
                            type="checkbox"
                            class="w-3.5 h-3.5 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] focus:ring-[#562FD6]/30"
                        />
                        <Shield class="w-3.5 h-3.5 shrink-0" />
                        <span>API-SSL (8729)</span>
                    </label>

                    <label
                        class="inline-flex items-center justify-center sm:justify-start gap-2 px-3.5 py-2.5 sm:py-2 rounded-xl border text-xs font-semibold cursor-pointer select-none transition-colors"
                        :class="
                            form.is_active
                                ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                : 'border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-[#0e1427] text-slate-600 dark:text-slate-300'
                        "
                    >
                        <input
                            v-model="form.is_active"
                            type="checkbox"
                            class="w-3.5 h-3.5 rounded border-slate-300 dark:border-slate-600 text-emerald-600 focus:ring-emerald-500/30"
                        />
                        <span>Router Aktif</span>
                    </label>
                </div>
            </form>

            <template #footer>
                <div class="grid grid-cols-2 sm:flex sm:items-center sm:justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showModal = false"
                        class="px-4 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 transition-colors cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="router-nas-form"
                        :disabled="form.processing"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-md shadow-[#562FD6]/25 disabled:opacity-60 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else class="w-4 h-4" />
                        <span>{{ editingRouter ? 'Simpan Perubahan' : 'Tambah Router & NAS' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Push RADIUS Config to MikroTik Modal -->
        <AppModal
            :show="Boolean(setupRadiusRouter)"
            max-width="md"
            title="Tambah RADIUS di MikroTik"
            :subtitle="setupRadiusRouter ? `${setupRadiusRouter.name} (${setupRadiusRouter.host})` : ''"
            icon-bg="bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA]"
            @close="setupRadiusRouter = null"
        >
            <template #icon>
                <Radio class="w-5 h-5" />
            </template>

            <form v-if="setupRadiusRouter" id="setup-radius-form" class="space-y-4" @submit.prevent="submitSetupRadius">
                <p class="text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                    Menambahkan entry <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[11px]">/radius</code>, mengaktifkan <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[11px]">CoA port {{ setupRadiusRouter.coa_port }}</code>, serta mengaktifkan <code class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-mono text-[11px]">use-radius=yes</code> di router ini.
                </p>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">IP Server FreeRADIUS</label>
                    <input
                        v-model="setupRadiusForm.radius_server_ip"
                        type="text"
                        required
                        placeholder="Contoh: 192.168.201.27"
                        :class="[inputBaseClass, 'font-mono']"
                    />
                    <p v-if="setupRadiusForm.errors.radius_server_ip" class="text-xs text-rose-500 mt-1">{{ setupRadiusForm.errors.radius_server_ip }}</p>
                </div>
            </form>

            <template #footer>
                <div class="grid grid-cols-2 sm:flex sm:items-center sm:justify-end gap-2.5">
                    <button
                        type="button"
                        @click="setupRadiusRouter = null"
                        class="px-4 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 text-slate-700 dark:text-slate-200 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="setup-radius-form"
                        :disabled="setupRadiusForm.processing"
                        class="inline-flex items-center justify-center gap-1.5 px-4 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-md shadow-[#562FD6]/25 disabled:opacity-60 cursor-pointer"
                    >
                        <Loader2 v-if="setupRadiusForm.processing" class="w-3.5 h-3.5 animate-spin" />
                        <span>Push ke MikroTik</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Test API & Hotspot Profiles Modal -->
        <AppModal
            :show="Boolean(testResultModal)"
            max-width="md"
            title="Cek MikroTik API"
            :subtitle="testResultModal ? testResultModal.router.name : ''"
            icon-bg="bg-cyan-500/10 text-cyan-600 dark:text-cyan-400"
            @close="testResultModal = null"
        >
            <template #icon>
                <Wifi class="w-5 h-5" />
            </template>

            <div v-if="testResultModal" class="space-y-4">
                <div
                    v-if="testResultModal.status?.connected"
                    class="rounded-2xl border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-950/40 p-3.5 text-xs text-emerald-800 dark:text-emerald-200 space-y-1"
                >
                    <div class="font-bold">Terhubung ke {{ testResultModal.status.identity }} ({{ testResultModal.status.latency_ms }} ms)</div>
                    <div>RouterOS {{ testResultModal.status.version }} • {{ testResultModal.profiles_count }} Hotspot User Profile ditemukan</div>
                </div>
                <div
                    v-else
                    class="rounded-2xl border border-rose-200 dark:border-rose-800 bg-rose-50 dark:bg-rose-950/40 p-3.5 text-xs text-rose-700 dark:text-rose-300"
                >
                    {{ testResultModal.status?.error || 'Tidak dapat terhubung ke MikroTik API.' }}
                </div>

                <div v-if="testResultModal.profiles?.length > 0" class="space-y-1.5">
                    <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Hotspot User Profiles (Mikrotik-Group):</div>
                    <div
                        v-for="p in testResultModal.profiles"
                        :key="p.name"
                        class="flex items-center justify-between px-3 py-2 rounded-xl bg-slate-50 dark:bg-slate-900 border border-slate-200/70 dark:border-slate-800 text-xs"
                    >
                        <span class="font-semibold text-slate-800 dark:text-slate-100">{{ p.name }}</span>
                        <span class="font-mono text-[11px] text-slate-500">
                            {{ p.parent_queue && p.parent_queue !== 'none' ? `Queue: ${p.parent_queue}` : (p.rate_limit || 'Default') }}
                        </span>
                    </div>
                </div>
            </div>

            <template #footer>
                <div class="flex justify-end">
                    <button
                        type="button"
                        @click="testResultModal = null"
                        class="w-full sm:w-auto px-5 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 text-slate-700 dark:text-slate-200 cursor-pointer"
                    >
                        Tutup
                    </button>
                </div>
            </template>
        </AppModal>
    </AppLayout>
</template>
