<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Download,
    Edit3,
    Loader2,
    Plus,
    Power,
    Radio,
    RefreshCw,
    RotateCcw,
    Save,
    Search,
    ShieldCheck,
    ShieldOff,
    Trash2,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';

const { confirm: confirmDialog } = useConfirm();

const props = defineProps({
    users: { type: Array, default: () => [] },
    profiles: { type: Array, default: () => [] },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    branding: { type: Object, default: () => ({ currency: 'Rp' }) },
    filters: { type: Object, default: () => ({ profile: '', status: 'all', search: '' }) },
});

const search = ref(props.filters.search || '');
const selectedProfile = ref(props.filters.profile || '');
const selectedStatus = ref(props.filters.status || 'all');
const showModal = ref(false);
const editingUser = ref(null);

const form = useForm({
    customer_name: '',
    username: '',
    password: '',
    service_package_id: props.profiles[0]?.id ?? '',
    profile: props.profiles[0]?.name || '',
    static_ip: '',
    caller_id: '',
    is_active: true,
    notes: '',
});

watch(
    () => form.service_package_id,
    (pkgId) => {
        const pkg = props.profiles.find((p) => Number(p.id) === Number(pkgId));
        if (pkg) form.profile = pkg.name;
    }
);

const filteredUsers = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.users.filter((u) => {
        if (selectedProfile.value && u.profile !== selectedProfile.value) return false;
        if (selectedStatus.value === 'active' && !u.is_active) return false;
        if (selectedStatus.value === 'disabled' && u.is_active) return false;
        if (!q) return true;
        return (
            (u.customer_name || '').toLowerCase().includes(q) ||
            (u.username || '').toLowerCase().includes(q) ||
            (u.profile || '').toLowerCase().includes(q) ||
            (u.static_ip || '').toLowerCase().includes(q) ||
            (u.live_ip || '').toLowerCase().includes(q) ||
            (u.notes || '').toLowerCase().includes(q)
        );
    });
});

const {
    currentPage,
    perPage,
    paginatedItems: paginatedUsers,
} = useTablePagination('pppoe-users', filteredUsers, {
    defaultPerPage: 25,
    resetOn: [search, selectedProfile, selectedStatus],
});

const openAddModal = () => {
    editingUser.value = null;
    form.reset();
    form.clearErrors();
    form.service_package_id = props.profiles[0]?.id ?? '';
    form.profile = props.profiles[0]?.name || '';
    form.is_active = true;
    showModal.value = true;
};

const openEditModal = (u) => {
    editingUser.value = u;
    form.clearErrors();
    form.customer_name = u.customer_name;
    form.username = u.username;
    form.password = u.password;
    form.service_package_id = u.service_package_id || '';
    form.profile = u.profile === '-' ? '' : u.profile;
    form.static_ip = u.static_ip || '';
    form.caller_id = u.caller_id || '';
    form.is_active = Boolean(u.is_active);
    form.notes = u.notes || '';
    showModal.value = true;
};

const submitUser = () => {
    if (editingUser.value) {
        form.put(`/radius/pppoe-users/${editingUser.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/radius/pppoe-users', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const toggleUserStatus = async (u) => {
    const isolating = u.is_active;
    const ok = await confirmDialog({
        title: isolating ? 'Isolir Pelanggan PPPoE?' : 'Aktifkan Kembali Pelanggan?',
        message: isolating
            ? 'Pelanggan akan ditolak (Auth-Type Reject) dan sesi PPPoE aktif akan diputus dari MikroTik.'
            : 'Pelanggan akan diaktifkan kembali agar bisa dial PPPoE secara normal.',
        detail: `${u.customer_name} (${u.username})`,
        confirmText: isolating ? 'Ya, Isolir' : 'Ya, Aktifkan',
        variant: isolating ? 'warning' : 'primary',
    });
    if (!ok) return;
    router.post(`/radius/pppoe-users/${u.id}/toggle`, {}, { preserveScroll: true });
};

const deleteUser = async (u) => {
    const ok = await confirmDialog({
        title: 'Hapus Pelanggan PPPoE?',
        message: 'Akun PPPoE akan dihapus permanen dari database dan FreeRADIUS.',
        detail: `${u.customer_name} (${u.username})`,
        confirmText: 'Ya, Hapus',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/pppoe-users/${u.id}`, { preserveScroll: true });
};

const syncAll = () => {
    router.post('/radius/pppoe-users/sync', {}, { preserveScroll: true });
};

const exportCsv = () => {
    window.location.href = '/radius/pppoe-users/export-csv';
};

const shortRateLimit = (rate) => {
    const raw = String(rate || '').trim();
    if (!raw) return '';
    return raw.split(/\s+/)[0] || raw;
};

const profileFilterOptions = computed(() => [
    { value: '', label: 'Semua Profile PPPoE' },
    ...props.profiles.map((p) => {
        const fullRate = String(p.rate_limit || '').trim();
        const shortRate = shortRateLimit(fullRate);
        return {
            value: p.name,
            label: p.name,
            badge: shortRate,
            description: fullRate && fullRate !== shortRate ? fullRate : '',
        };
    }),
]);

const statusFilterOptions = [
    { value: 'all', label: 'Semua Status' },
    { value: 'active', label: 'Aktif' },
    { value: 'disabled', label: 'Isolir / Nonaktif' },
];

const hasActiveFilters = computed(() =>
    Boolean(search.value.trim() || selectedProfile.value || selectedStatus.value !== 'all')
);

const resetFilters = () => {
    search.value = '';
    selectedProfile.value = '';
    selectedStatus.value = 'all';
};

const profileFormOptions = computed(() => [
    { value: '', label: 'Pilih Profile PPPoE' },
    ...props.profiles.map((p) => {
        const fullRate = String(p.rate_limit || '').trim();
        const shortRate = shortRateLimit(fullRate) || 'Unlimited';
        const poolText = p.remote_pool ? `Pool: ${p.remote_pool}` : 'Ikut pool default profile';
        return {
            value: p.id,
            label: p.name,
            badge: shortRate,
            description: fullRate && fullRate !== shortRate ? `${fullRate} • ${poolText}` : poolText,
        };
    }),
]);
</script>

<template>
    <Head title="Users PPPoE" />

    <AppLayout title="Pelanggan PPPoE (RADIUS)">
        <div class="space-y-4">
            <!-- Warning if FreeRADIUS DB offline -->
            <div
                v-if="!radiusConnected"
                class="rounded-2xl border border-amber-200 dark:border-amber-800/80 bg-amber-50/90 dark:bg-amber-950/40 px-4 py-3 flex items-start gap-3 text-xs text-amber-800 dark:text-amber-300"
            >
                <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5 text-amber-500" />
                <div>
                    <span class="font-bold">Database FreeRADIUS (`radius`) belum terhubung:</span>
                    {{ radiusError }} — Data pelanggan PPPoE tersimpan lokal dan bisa disinkronkan lewat tombol <strong>Sync RADIUS</strong>.
                </div>
            </div>

            <!-- Main PPPoE Users Card -->
            <div class="air-card overflow-hidden">
                <div class="px-6 py-5 border-b border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center">
                            <Radio class="w-4 h-4" />
                        </div>
                        <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                            Daftar User PPPoE ({{ filteredUsers.length }})
                        </h2>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="syncAll"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-[#F6F7FB] hover:bg-slate-200/70 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 cursor-pointer"
                        >
                            <RefreshCw class="w-3.5 h-3.5" />
                            <span>Sync RADIUS</span>
                        </button>

                        <button
                            type="button"
                            @click="exportCsv"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-semibold bg-slate-700 hover:bg-slate-600 text-white cursor-pointer"
                        >
                            <Download class="w-3.5 h-3.5" />
                            <span>CSV</span>
                        </button>

                        <button
                            type="button"
                            @click="openAddModal"
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-lg shadow-[#562FD6]/25 cursor-pointer"
                        >
                            <Plus class="w-4 h-4" />
                            <span>Tambah User PPPoE</span>
                        </button>
                    </div>
                </div>

                <!-- Filters -->
                <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800/70 flex flex-wrap items-center gap-2.5">
                    <div class="relative w-56">
                        <Search class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            v-model="search"
                            type="text"
                            placeholder="Cari nama, username, IP..."
                            class="w-full pl-8 pr-3 py-1.5 rounded-xl text-xs border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#1a2238] text-slate-900 dark:text-slate-100"
                        />
                    </div>

                    <div class="w-48">
                        <AppSelect
                            v-model="selectedProfile"
                            :options="profileFilterOptions"
                            size="sm"
                            :menu-min-width="260"
                            trigger-class="!bg-slate-50 dark:!bg-[#1a2238]"
                        />
                    </div>

                    <div class="w-40">
                        <AppSelect
                            v-model="selectedStatus"
                            :options="statusFilterOptions"
                            size="sm"
                            :menu-min-width="175"
                            trigger-class="!bg-slate-50 dark:!bg-[#1a2238]"
                        />
                    </div>

                    <button
                        v-if="hasActiveFilters"
                        type="button"
                        @click="resetFilters"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-rose-50 dark:hover:bg-rose-500/15 hover:text-rose-600 dark:hover:text-rose-300 hover:border-rose-200 dark:hover:border-rose-500/30 text-slate-600 dark:text-slate-300 transition-colors cursor-pointer shrink-0"
                        title="Reset semua filter"
                    >
                        <RotateCcw class="w-3.5 h-3.5" />
                        <span>Reset Filter</span>
                    </button>
                </div>

                <!-- Table -->
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs whitespace-nowrap">
                        <thead class="bg-slate-50 dark:bg-[#0e1528] text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                            <tr>
                                <th class="px-4 py-3 font-semibold text-center w-28">Action</th>
                                <th class="px-3 py-3 font-semibold w-10">No</th>
                                <th class="px-4 py-3 font-semibold">Pelanggan &amp; Username</th>
                                <th class="px-4 py-3 font-semibold">Password</th>
                                <th class="px-4 py-3 font-semibold">Profile PPPoE</th>
                                <th class="px-4 py-3 font-semibold">IP Address</th>
                                <th class="px-4 py-3 font-semibold">Status</th>
                                <th class="px-4 py-3 font-semibold">Catatan</th>
                            </tr>
                        </thead>

                        <tbody v-if="paginatedUsers.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <tr v-for="(u, idx) in paginatedUsers" :key="u.id" class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-2.5 text-center">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button" @click="openEditModal(u)" class="p-1 rounded-lg text-violet-500 hover:bg-violet-500/15 cursor-pointer" title="Edit">
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="toggleUserStatus(u)"
                                            :class="[
                                                'p-1 rounded-lg cursor-pointer',
                                                u.is_active ? 'text-amber-500 hover:bg-amber-500/15' : 'text-emerald-500 hover:bg-emerald-500/15',
                                            ]"
                                            :title="u.is_active ? 'Isolir / Nonaktifkan' : 'Aktifkan kembali'"
                                        >
                                            <ShieldOff v-if="u.is_active" class="w-3.5 h-3.5" />
                                            <ShieldCheck v-else class="w-3.5 h-3.5" />
                                        </button>
                                        <button type="button" @click="deleteUser(u)" class="p-1 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer" title="Hapus">
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>

                                <td class="px-3 py-2.5 text-slate-400">{{ (currentPage - 1) * perPage + idx + 1 }}</td>

                                <td class="px-4 py-2.5">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ u.customer_name }}</div>
                                    <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400">{{ u.username }}</div>
                                </td>

                                <td class="px-4 py-2.5 font-mono text-slate-600 dark:text-slate-300">{{ u.password }}</td>

                                <td class="px-4 py-2.5">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-violet-500/20 text-violet-600 dark:text-violet-300">
                                        {{ u.profile }}
                                    </span>
                                </td>

                                <td class="px-4 py-2.5 font-mono">
                                    <div v-if="u.live_ip" class="text-emerald-600 dark:text-emerald-400 font-semibold">{{ u.live_ip }}</div>
                                    <div v-else-if="u.static_ip" class="text-slate-700 dark:text-slate-200">{{ u.static_ip }} <span class="text-[10px] text-slate-400">(statis)</span></div>
                                    <span v-else class="text-slate-400">Dynamic Pool</span>
                                </td>

                                <td class="px-4 py-2.5">
                                    <span v-if="!u.is_active" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-rose-500/15 text-rose-600 dark:text-rose-400">
                                        <Power class="w-3 h-3" /> Isolir
                                    </span>
                                    <span v-else-if="u.is_online" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                        Online
                                    </span>
                                    <span v-else class="text-slate-500 dark:text-slate-400">
                                        Offline
                                    </span>
                                </td>

                                <td class="px-4 py-2.5 text-slate-500 dark:text-slate-400 max-w-xs truncate">{{ u.notes || '-' }}</td>
                            </tr>
                        </tbody>

                        <tbody v-else>
                            <tr>
                                <td colspan="8" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                    Belum ada pelanggan PPPoE. Klik <strong>+ Tambah User PPPoE</strong> untuk menambahkan akun PPPoE baru.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <TablePagination
                    v-model:page="currentPage"
                    v-model:per-page="perPage"
                    :total="filteredUsers.length"
                />
            </div>
        </div>

        <!-- Add / Edit PPPoE User Modal -->
        <AppModal
            :show="showModal"
            max-width="xl"
            :title="editingUser ? 'Edit User PPPoE' : 'Tambah User PPPoE'"
            :subtitle="editingUser ? `Perbarui akun PPPoE untuk ${editingUser.customer_name || editingUser.username}` : 'Buat akun pelanggan PPPoE baru dan sinkronkan ke FreeRADIUS'"
            icon-bg="bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]"
            @close="showModal = false"
        >
            <template #icon>
                <Radio class="w-5 h-5" />
            </template>

            <form id="pppoe-user-form" class="space-y-4" @submit.prevent="submitUser">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Nama Pelanggan <span class="text-rose-500">*</span>
                    </label>
                    <input
                        v-model="form.customer_name"
                        type="text"
                        required
                        placeholder="Contoh: Budi Santoso - Blok C4"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                    <p v-if="form.errors.customer_name" class="text-xs text-rose-500 mt-1">{{ form.errors.customer_name }}</p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Username PPPoE <span class="text-rose-500">*</span>
                        </label>
                        <input
                            v-model="form.username"
                            type="text"
                            required
                            placeholder="budi@pppoe"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                        <p v-if="form.errors.username" class="text-xs text-rose-500 mt-1">{{ form.errors.username }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Password PPPoE <span class="text-rose-500">*</span>
                        </label>
                        <input
                            v-model="form.password"
                            type="text"
                            required
                            placeholder="Password dial-up"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Profile PPPoE</label>
                    <AppSelect
                        v-model="form.service_package_id"
                        :options="profileFormOptions"
                        placeholder="Pilih Profile PPPoE"
                    />
                    <p v-if="profiles.length === 0" class="text-[11px] text-amber-500 mt-1">
                        Belum ada Profile PPPoE. Buat terlebih dahulu di menu <strong>RADIUS Profiles &rarr; Tab PPPoE</strong>.
                    </p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            IP Statis <span class="font-normal text-slate-400">(Opsional)</span>
                        </label>
                        <input
                            v-model="form.static_ip"
                            type="text"
                            placeholder="Kosong = Dynamic Pool"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                        <p v-if="form.errors.static_ip" class="text-xs text-rose-500 mt-1">{{ form.errors.static_ip }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Lock MAC / Caller-ID <span class="font-normal text-slate-400">(Opsional)</span>
                        </label>
                        <input
                            v-model="form.caller_id"
                            type="text"
                            placeholder="AA:BB:CC:DD:EE:FF"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Catatan / Alamat <span class="font-normal text-slate-400">(Opsional)</span>
                    </label>
                    <input
                        v-model="form.notes"
                        type="text"
                        placeholder="Alamat atau catatan pelanggan"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                </div>

                <label
                    class="flex items-center gap-2.5 px-3.5 py-3 rounded-xl border text-xs font-semibold cursor-pointer select-none transition-colors"
                    :class="
                        form.is_active
                            ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                            : 'border-rose-500/30 bg-rose-500/5 text-rose-600 dark:text-rose-300'
                    "
                >
                    <input v-model="form.is_active" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-emerald-600 shrink-0" />
                    <span>Status Akun Aktif (hapus centang untuk Isolir / Reject)</span>
                </label>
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
                        form="pppoe-user-form"
                        :disabled="form.processing"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-md shadow-[#562FD6]/25 disabled:opacity-60 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else class="w-4 h-4" />
                        <span>Simpan User PPPoE</span>
                    </button>
                </div>
            </template>
        </AppModal>
    </AppLayout>
</template>
