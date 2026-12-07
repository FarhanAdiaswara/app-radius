<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Cookie,
    Edit3,
    Infinity as InfinityIcon,
    Layers,
    Loader2,
    Plus,
    Radio,
    RefreshCw,
    Save,
    Search,
    Sparkles,
    Trash2,
    Wifi,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';
import { useToast } from '../../Composables/useToast';

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const props = defineProps({
    profiles: { type: Array, default: () => [] },
    mikrotikGroups: { type: Array, default: () => [] },
    mikrotikPppGroups: { type: Array, default: () => [] },
    mikrotikIpPools: { type: Array, default: () => [] },
    mikrotikConnected: { type: Boolean, default: false },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    branding: { type: Object, default: () => ({ currency: 'Rp' }) },
    initialTab: { type: String, default: 'hotspot' },
});

const activeTab = ref(props.initialTab === 'pppoe' ? 'pppoe' : 'hotspot');
const search = ref('');
const showModal = ref(false);
const editingProfile = ref(null);
const groupMode = ref('select'); // 'select' | 'manual' | 'auto'
const customPoolInput = ref(false);

const form = useForm({
    name: '',
    service_type: 'hotspot',
    mikrotik_group: '',
    auto_create_mikrotik_group: false,
    local_address: '',
    remote_pool: '',
    rate_limit: '',
    validity: '',
    expire_mode: 'rem',
    shared_users: 1,
    add_mac_cookie: false,
    mac_cookie_timeout: '3d 00:00:00',
    sync_mikrotik_cookie: true,
    price: 0,
    selling_price: 0,
    description: '',
});

const hotspotCount = computed(() => props.profiles.filter((p) => (p.service_type || 'hotspot') === 'hotspot').length);
const pppoeCount = computed(() => props.profiles.filter((p) => p.service_type === 'pppoe').length);

const availableMtGroups = computed(() =>
    form.service_type === 'pppoe' ? props.mikrotikPppGroups : props.mikrotikGroups
);

const normalizedProfilePreview = computed(() =>
    (form.name || '').trim().replace(/\s+/g, '-')
);

const systemAutoGroupPreview = computed(() => {
    const cleanName = normalizedProfilePreview.value;
    if (!cleanName) return '';
    const prefix = form.service_type === 'pppoe' ? 'rad-pppoe' : 'rad-hs';
    const idToken = editingProfile.value?.id ? String(editingProfile.value.id) : '{id}';
    return `${prefix}-${idToken}-${cleanName}`.slice(0, 64);
});

const autoGroupTargetName = computed(() => {
    const manual = (form.mikrotik_group || '').trim().replace(/\s+/g, '-');
    return manual || systemAutoGroupPreview.value;
});

watch(groupMode, (mode) => {
    form.auto_create_mikrotik_group = mode === 'auto';
});

const setGroupMode = (mode) => {
    groupMode.value = mode;
    if (mode === 'auto') {
        form.auto_create_mikrotik_group = true;
    } else {
        form.auto_create_mikrotik_group = false;
    }
};

watch(
    () => form.expire_mode,
    (mode) => {
        if (mode === 'unlimited') {
            form.validity = '';
        }
    }
);

watch(
    () => form.service_type,
    (type) => {
        if (type === 'pppoe') {
            form.expire_mode = 'unlimited';
            form.validity = '';
            form.add_mac_cookie = false;
            form.sync_mikrotik_cookie = false;
        }
        if (groupMode.value === 'select' && availableMtGroups.value.length === 0) {
            groupMode.value = 'manual';
        }
    }
);

// Auto-fill Remote Pool / Local Address hint when picking a MikroTik PPP Profile
watch(
    () => form.mikrotik_group,
    (gName) => {
        if (form.service_type !== 'pppoe' || !gName) return;
        const match = props.mikrotikPppGroups.find((p) => p.name === gName);
        if (match && !editingProfile.value) {
            if (!form.local_address && match.local_address) form.local_address = match.local_address;
            if (!form.remote_pool && match.remote_address) form.remote_pool = match.remote_address;
        }
    }
);

const filteredProfiles = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.profiles.filter((p) => {
        const type = p.service_type || 'hotspot';
        if (type !== activeTab.value) return false;
        if (!q) return true;
        return (
            (p.name || '').toLowerCase().includes(q) ||
            (p.mikrotik_group || '').toLowerCase().includes(q) ||
            (p.rate_limit || '').toLowerCase().includes(q) ||
            (p.remote_pool || '').toLowerCase().includes(q) ||
            (p.validity || '').toLowerCase().includes(q) ||
            (p.description || '').toLowerCase().includes(q)
        );
    });
});

const {
    currentPage,
    perPage,
    paginatedItems: paginatedProfiles,
} = useTablePagination(() => `profiles:${activeTab.value}`, filteredProfiles, {
    defaultPerPage: 10,
    resetOn: [search],
});

const openAddModal = () => {
    editingProfile.value = null;
    form.reset();
    form.clearErrors();
    form.service_type = activeTab.value;
    form.expire_mode = activeTab.value === 'pppoe' ? 'unlimited' : 'rem';
    form.shared_users = 1;
    form.add_mac_cookie = false;
    form.mac_cookie_timeout = '3d 00:00:00';
    form.sync_mikrotik_cookie = activeTab.value === 'hotspot';
    form.price = 0;
    form.selling_price = 0;
    form.auto_create_mikrotik_group = false;
    groupMode.value = availableMtGroups.value.length > 0 ? 'select' : 'manual';
    customPoolInput.value = props.mikrotikIpPools.length === 0;
    showModal.value = true;
};

const openEditModal = (profile) => {
    editingProfile.value = profile;
    const type = profile.service_type || 'hotspot';
    const mtList = type === 'pppoe' ? props.mikrotikPppGroups : props.mikrotikGroups;
    const hasMatchInMt = mtList.some((g) => g.name === profile.mikrotik_group);
    const hasPoolInMt = props.mikrotikIpPools.some((pool) => pool.name === profile.remote_pool);

    form.clearErrors();
    form.name = profile.name;
    form.service_type = type;
    form.mikrotik_group = profile.mikrotik_group || '';
    form.auto_create_mikrotik_group = false;
    form.local_address = profile.local_address || '';
    form.remote_pool = profile.remote_pool || '';
    form.rate_limit = profile.rate_limit || '';
    form.expire_mode = type === 'pppoe' || profile.expire_mode === 'unlimited' ? 'unlimited' : 'rem';
    form.validity = form.expire_mode === 'unlimited' ? '' : (profile.validity || '');
    form.shared_users = Number(profile.shared_users || 1);
    form.add_mac_cookie = type === 'hotspot' && Boolean(profile.add_mac_cookie);
    form.mac_cookie_timeout = profile.mac_cookie_timeout || '3d 00:00:00';
    form.sync_mikrotik_cookie = type === 'hotspot' && Boolean(profile.add_mac_cookie);
    form.price = Number(profile.price || 0);
    form.selling_price = Number(profile.selling_price || 0);
    form.description = profile.description || '';
    groupMode.value = mtList.length === 0 || (Boolean(profile.mikrotik_group) && !hasMatchInMt) ? 'manual' : 'select';
    customPoolInput.value =
        props.mikrotikIpPools.length === 0 || (Boolean(profile.remote_pool) && !hasPoolInMt);
    showModal.value = true;
};

const submitProfile = () => {
    if (form.service_type === 'pppoe') {
        form.selling_price = form.price;
    }

    if (editingProfile.value) {
        form.put(`/radius/profiles/${editingProfile.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/radius/profiles', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const deleteProfile = async (profile) => {
    if ((profile.users_count || 0) > 0) {
        toast.warning(
            `Profil "${profile.name}" tidak dapat dihapus karena masih digunakan oleh ${profile.users_count} user/voucher.`,
            { title: 'Profil Sedang Digunakan' }
        );
        return;
    }

    const hasCustomMtGroup =
        profile.mikrotik_group &&
        !['default', 'default-encryption'].includes(String(profile.mikrotik_group).toLowerCase());
    const ok = await confirmDialog({
        title: 'Hapus RADIUS Profile?',
        message: hasCustomMtGroup
            ? `Profil ini akan dihapus dari database, FreeRADIUS, serta grup "${profile.mikrotik_group}" di MikroTik (jika tidak dipakai profil lain).`
            : 'Profil ini akan dihapus dari database utama dan atribut grup di FreeRADIUS.',
        detail: profile.name,
        confirmText: 'Ya, Hapus',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/profiles/${profile.id}`, { preserveScroll: true });
};

const syncAllToRadius = () => {
    router.post('/radius/profiles/sync', {}, { preserveScroll: true });
};

const formatNominal = (val) => Number(val || 0).toLocaleString('id-ID');

const inputBaseClass =
    'w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 dark:placeholder:text-slate-500 transition-all focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20';

const mtGroupOptions = computed(() => [
    { value: '', label: 'Otomatis / Default', description: 'Gunakan profile default MikroTik' },
    ...availableMtGroups.value.map((g) => ({
        value: g.name,
        label: g.name,
        badge: form.service_type === 'pppoe' ? g.remote_address || '' : '',
        description:
            form.service_type === 'pppoe'
                ? [
                      g.remote_address ? `Pool: ${g.remote_address}` : null,
                      g.parent_queue && g.parent_queue !== 'none' ? `Queue: ${g.parent_queue}` : null,
                  ]
                      .filter(Boolean)
                      .join(' • ')
                : g.parent_queue && g.parent_queue !== 'none'
                    ? `Parent Queue: ${g.parent_queue}`
                    : '',
    })),
]);

const expireModeOptions = [
    { value: 'rem', label: 'Auto Remove', description: 'Hapus otomatis saat masa aktif berakhir' },
    { value: 'unlimited', label: 'Unlimited', description: 'Tanpa batas waktu / akun admin' },
];

const ipPoolOptions = computed(() => [
    { value: '', label: 'Ikut PPP Profile / Kosong', description: 'Tidak menimpa pool dari PPP Profile' },
    ...props.mikrotikIpPools.map((pool) => ({
        value: pool.name,
        label: pool.name,
        description: pool.ranges || '',
    })),
]);
</script>

<template>
    <Head title="RADIUS Profiles" />

    <AppLayout title="RADIUS Profiles">
        <div class="space-y-4">
            <!-- Warning if FreeRADIUS DB offline -->
            <div
                v-if="!radiusConnected"
                class="rounded-2xl border border-amber-200 dark:border-amber-800/80 bg-amber-50/90 dark:bg-amber-950/40 px-4 py-3 flex items-start gap-3 text-xs text-amber-800 dark:text-amber-300"
            >
                <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5 text-amber-500" />
                <div>
                    <span class="font-bold">Database FreeRADIUS (`radius`) belum terhubung:</span>
                    {{ radiusError }} — Profil tetap tersimpan di database utama dan bisa disinkronkan nanti lewat tombol <strong>Sync RADIUS</strong>.
                </div>
            </div>

            <!-- Profiles Card -->
            <div class="air-card overflow-hidden">
                <!-- Header + Service Type Tabs -->
                <div class="px-6 py-5 border-b border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex items-center gap-2.5">
                            <div class="w-9 h-9 rounded-2xl bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA] flex items-center justify-center">
                                <Layers class="w-4 h-4" />
                            </div>
                            <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                                RADIUS Profiles
                            </h2>
                        </div>

                        <!-- Hotspot vs PPPoE Switcher -->
                        <div class="inline-flex rounded-2xl bg-[#F6F7FB] dark:bg-[#0E1124] p-1 border border-slate-200/70 dark:border-slate-800">
                            <button
                                type="button"
                                @click="activeTab = 'hotspot'"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer',
                                    activeTab === 'hotspot'
                                        ? 'bg-[#14C3D6] text-white shadow-md shadow-[#14C3D6]/25'
                                        : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                                ]"
                            >
                                <Wifi class="w-3.5 h-3.5" />
                                <span>Hotspot ({{ hotspotCount }})</span>
                            </button>
                            <button
                                type="button"
                                @click="activeTab = 'pppoe'"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer',
                                    activeTab === 'pppoe'
                                        ? 'bg-[#562FD6] text-white shadow-md shadow-[#562FD6]/25'
                                        : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                                ]"
                            >
                                <Radio class="w-3.5 h-3.5" />
                                <span>PPPoE ({{ pppoeCount }})</span>
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            @click="syncAllToRadius"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-[#F6F7FB] hover:bg-slate-200/70 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 cursor-pointer"
                        >
                            <RefreshCw class="w-3.5 h-3.5" />
                            <span>Sync RADIUS</span>
                        </button>

                        <button
                            type="button"
                            @click="openAddModal"
                            :class="[
                                'inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl text-xs font-bold text-white shadow-lg transition-all cursor-pointer',
                                activeTab === 'pppoe'
                                    ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] shadow-[#562FD6]/25'
                                    : 'bg-gradient-to-r from-[#14C3D6] to-[#0EA5B7] shadow-[#14C3D6]/25',
                            ]"
                        >
                            <Plus class="w-4 h-4" />
                            <span>{{ activeTab === 'pppoe' ? 'Add PPPoE Profile' : 'Add Hotspot Profile' }}</span>
                        </button>
                    </div>
                </div>

                <!-- Search Bar -->
                <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800/70">
                    <div class="relative max-w-xs">
                        <Search class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            v-model="search"
                            type="text"
                            :placeholder="activeTab === 'pppoe' ? 'Cari profile PPPoE...' : 'Cari profile Hotspot...'"
                            class="w-full pl-8 pr-3 py-1.5 rounded-xl text-xs border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-slate-900/90 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                        />
                    </div>
                </div>

                <!-- HOTSPOT PROFILES TABLE -->
                <div v-if="activeTab === 'hotspot'" class="overflow-x-auto">
                    <table class="w-full text-left text-xs whitespace-nowrap">
                        <thead class="bg-slate-50 dark:bg-[#0e1528] text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                            <tr>
                                <th class="px-4 py-3 font-semibold text-center w-24">Action</th>
                                <th class="px-4 py-3 font-semibold">Profile</th>
                                <th class="px-4 py-3 font-semibold">MikroTik Group</th>
                                <th class="px-4 py-3 font-semibold">Rate Limit</th>
                                <th class="px-4 py-3 font-semibold">Validity</th>
                                <th class="px-4 py-3 font-semibold">Expired Mode</th>
                                <th class="px-4 py-3 font-semibold">MAC Cookie</th>
                                <th class="px-4 py-3 font-semibold text-center">Shared</th>
                                <th class="px-4 py-3 font-semibold text-right">Price</th>
                                <th class="px-4 py-3 font-semibold text-right">Selling Price</th>
                                <th class="px-4 py-3 font-semibold">Description</th>
                            </tr>
                        </thead>

                        <tbody v-if="paginatedProfiles.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <tr v-for="p in paginatedProfiles" :key="p.id" class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        <button type="button" @click="openEditModal(p)" class="p-1 rounded-lg text-indigo-500 hover:bg-indigo-500/15 cursor-pointer" title="Edit Profile">
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="deleteProfile(p)"
                                            :class="(p.users_count || 0) > 0
                                                ? 'p-1 rounded-lg text-slate-300 dark:text-slate-600 cursor-not-allowed'
                                                : 'p-1 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer'"
                                            :title="(p.users_count || 0) > 0
                                                ? `Tidak dapat dihapus — sedang digunakan oleh ${p.users_count} user/voucher`
                                                : 'Delete Profile'"
                                        >
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>
                                <td class="px-4 py-3 font-bold text-slate-900 dark:text-white">{{ p.name }}</td>
                                <td class="px-4 py-3">
                                    <span v-if="p.mikrotik_group" class="inline-flex items-center px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-cyan-500/15 text-cyan-700 dark:text-cyan-300">
                                        {{ p.mikrotik_group }}
                                    </span>
                                    <span v-else class="text-slate-400">-</span>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-700 dark:text-slate-200">{{ p.rate_limit || '-' }}</td>
                                <td class="px-4 py-3 text-slate-700 dark:text-slate-200">
                                    <span v-if="p.expire_mode === 'unlimited'" class="inline-flex items-center gap-1 text-cyan-600 dark:text-cyan-400 font-semibold">
                                        <InfinityIcon class="w-3.5 h-3.5" /> Unlimited
                                    </span>
                                    <span v-else>{{ p.validity || '-' }}</span>
                                </td>
                                <td class="px-4 py-3">
                                    <span v-if="p.expire_mode === 'rem'" class="inline-flex items-center px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                        Auto Remove
                                    </span>
                                    <span v-else class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-cyan-500/15 text-cyan-700 dark:text-cyan-300">
                                        <InfinityIcon class="w-3 h-3" /> Unlimited
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <span v-if="p.add_mac_cookie" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-mono font-semibold bg-amber-500/15 text-amber-700 dark:text-amber-300">
                                        <Cookie class="w-3 h-3" /> {{ p.mac_cookie_timeout || '3d 00:00:00' }}
                                    </span>
                                    <span v-else class="text-slate-400">-</span>
                                </td>
                                <td class="px-4 py-3 text-center text-slate-700 dark:text-slate-200">{{ p.shared_users }}</td>
                                <td class="px-4 py-3 text-right font-mono text-slate-700 dark:text-slate-200">{{ formatNominal(p.price) }}</td>
                                <td class="px-4 py-3 text-right font-mono font-semibold text-slate-900 dark:text-white">{{ formatNominal(p.selling_price) }}</td>
                                <td class="px-4 py-3 text-slate-500 dark:text-slate-400 max-w-xs truncate">{{ p.description || '-' }}</td>
                            </tr>
                        </tbody>

                        <tbody v-else>
                            <tr>
                                <td colspan="11" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                    Belum ada RADIUS Profile Hotspot. Klik <strong>+ Add Hotspot Profile</strong>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- PPPOE PROFILES TABLE (No Validity, No Expired Mode, No MAC Cookie!) -->
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-left text-xs whitespace-nowrap">
                        <thead class="bg-slate-50 dark:bg-[#0e1528] text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                            <tr>
                                <th class="px-4 py-3 font-semibold text-center w-24">Action</th>
                                <th class="px-4 py-3 font-semibold">Profile PPPoE</th>
                                <th class="px-4 py-3 font-semibold">PPP Profile Group</th>
                                <th class="px-4 py-3 font-semibold">Local / Remote Pool</th>
                                <th class="px-4 py-3 font-semibold">Rate Limit</th>
                                <th class="px-4 py-3 font-semibold text-center">Only One / Shared</th>
                                <th class="px-4 py-3 font-semibold text-right">Harga / Bulan</th>
                                <th class="px-4 py-3 font-semibold">Description</th>
                            </tr>
                        </thead>

                        <tbody v-if="paginatedProfiles.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <tr v-for="p in paginatedProfiles" :key="p.id" class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        <button type="button" @click="openEditModal(p)" class="p-1 rounded-lg text-violet-500 hover:bg-violet-500/15 cursor-pointer" title="Edit PPPoE Profile">
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="deleteProfile(p)"
                                            :class="(p.users_count || 0) > 0
                                                ? 'p-1 rounded-lg text-slate-300 dark:text-slate-600 cursor-not-allowed'
                                                : 'p-1 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer'"
                                            :title="(p.users_count || 0) > 0
                                                ? `Tidak dapat dihapus — sedang digunakan oleh ${p.users_count} user/voucher`
                                                : 'Delete Profile'"
                                        >
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>
                                <td class="px-4 py-3 font-bold text-slate-900 dark:text-white">{{ p.name }}</td>
                                <td class="px-4 py-3">
                                    <span v-if="p.mikrotik_group" class="inline-flex items-center px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-violet-500/20 text-violet-600 dark:text-violet-300">
                                        {{ p.mikrotik_group }}
                                    </span>
                                    <span v-else class="text-slate-400">-</span>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-600 dark:text-slate-300">
                                    <span v-if="p.local_address || p.remote_pool">
                                        {{ p.local_address || 'auto' }} &rarr; {{ p.remote_pool || 'profile' }}
                                    </span>
                                    <span v-else class="text-slate-400">Ikut PPP Profile</span>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-700 dark:text-slate-200">{{ p.rate_limit || '-' }}</td>
                                <td class="px-4 py-3 text-center">
                                    <span class="px-2 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                        {{ p.shared_users === 1 ? 'Only One (1)' : `${p.shared_users} sesi` }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right font-mono font-semibold text-slate-900 dark:text-white">
                                    {{ branding.currency }} {{ formatNominal(p.price) }}
                                </td>
                                <td class="px-4 py-3 text-slate-500 dark:text-slate-400 max-w-xs truncate">{{ p.description || '-' }}</td>
                            </tr>
                        </tbody>

                        <tbody v-else>
                            <tr>
                                <td colspan="8" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                    Belum ada RADIUS Profile PPPoE. Klik <strong>+ Add PPPoE Profile</strong>.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <TablePagination
                    v-model:page="currentPage"
                    v-model:per-page="perPage"
                    :total="filteredProfiles.length"
                />
            </div>
        </div>

        <!-- Add / Edit RADIUS Profile Modal (Responsive Desktop + Mobile) -->
        <AppModal
            :show="showModal"
            max-width="2xl"
            :title="`${editingProfile ? 'Edit' : 'Tambah'} ${form.service_type === 'pppoe' ? 'PPPoE' : 'Hotspot'} RADIUS Profile`"
            :subtitle="form.service_type === 'pppoe' ? 'Atur paket PPPoE, pool IP, rate limit, dan biaya bulanan' : 'Atur profil voucher Hotspot, batas kecepatan, validity, dan harga'"
            :icon-bg="form.service_type === 'pppoe' ? 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]' : 'bg-[#14C3D6]/15 text-[#0EA5B7] dark:text-[#14C3D6]'"
            @close="showModal = false"
        >
            <template #icon>
                <Radio v-if="form.service_type === 'pppoe'" class="w-5 h-5" />
                <Wifi v-else class="w-5 h-5" />
            </template>

            <form id="radius-profile-form" class="space-y-4 sm:space-y-5" @submit.prevent="submitProfile">
                <!-- Service Type Switcher -->
                <div class="grid grid-cols-2 gap-2 p-1.5 rounded-2xl bg-slate-100/90 dark:bg-[#0d1224] border border-slate-200/80 dark:border-slate-800">
                    <button
                        type="button"
                        @click="form.service_type = 'hotspot'"
                        :class="[
                            'flex items-center justify-center gap-2 px-3 py-2.5 rounded-xl text-xs font-bold transition-all cursor-pointer',
                            form.service_type === 'hotspot'
                                ? 'bg-white dark:bg-[#14C3D6] text-[#0E7490] dark:text-white shadow-sm'
                                : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                        ]"
                    >
                        <Wifi class="w-4 h-4 shrink-0" />
                        <span class="truncate">Hotspot <span class="hidden sm:inline font-medium opacity-75">(Voucher)</span></span>
                    </button>
                    <button
                        type="button"
                        @click="form.service_type = 'pppoe'"
                        :class="[
                            'flex items-center justify-center gap-2 px-3 py-2.5 rounded-xl text-xs font-bold transition-all cursor-pointer',
                            form.service_type === 'pppoe'
                                ? 'bg-white dark:bg-[#562FD6] text-[#4A24B7] dark:text-white shadow-sm'
                                : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                        ]"
                    >
                        <Radio class="w-4 h-4 shrink-0" />
                        <span class="truncate">PPPoE <span class="hidden sm:inline font-medium opacity-75">(Rumahan)</span></span>
                    </button>
                </div>

                <!-- Section 1: Profil & Bandwidth -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/90 bg-slate-50/70 dark:bg-[#0e1427]/70 p-4 sm:p-5 space-y-4">
                    <div class="flex items-center gap-2.5">
                        <span class="w-6 h-6 rounded-lg bg-[#4A24B7]/12 text-[#4A24B7] dark:text-[#A78BFA] text-xs font-bold flex items-center justify-center">1</span>
                        <span class="text-xs font-bold uppercase tracking-wider text-[#1B1642] dark:text-slate-100">
                            Identitas &amp; Bandwidth
                        </span>
                    </div>

                    <div class="space-y-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Profile Name <span class="text-rose-500">*</span>
                            </label>
                            <input
                                v-model="form.name"
                                type="text"
                                required
                                :placeholder="form.service_type === 'pppoe' ? 'Contoh: PPPoE-20M atau Paket-Rumahan-50M' : 'Contoh: 2Hours-2M atau Admin-Unlimited'"
                                :class="inputBaseClass"
                            />
                            <p v-if="form.errors.name" class="text-xs text-rose-500 mt-1">{{ form.errors.name }}</p>
                        </div>

                        <!-- MikroTik Group -->
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                                    {{ form.service_type === 'pppoe' ? 'MikroTik PPP Profile Group' : 'MikroTik Hotspot Profile Group' }}
                                </label>

                                <!-- Mode Switcher: Pilih MikroTik / Manual / Otomatis -->
                                <div class="inline-flex items-center gap-1 p-0.5 rounded-xl bg-slate-200/70 dark:bg-slate-800/90 border border-slate-200/80 dark:border-slate-700/70">
                                    <button
                                        v-if="availableMtGroups.length > 0"
                                        type="button"
                                        @click="setGroupMode('select')"
                                        :class="[
                                            'px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-all cursor-pointer',
                                            groupMode === 'select'
                                                ? 'bg-white dark:bg-[#1a2238] text-[#1B1642] dark:text-white shadow-xs'
                                                : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                                        ]"
                                    >
                                        Pilih MikroTik
                                    </button>
                                    <button
                                        type="button"
                                        @click="setGroupMode('manual')"
                                        :class="[
                                            'px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-all cursor-pointer',
                                            groupMode === 'manual'
                                                ? 'bg-white dark:bg-[#1a2238] text-[#1B1642] dark:text-white shadow-xs'
                                                : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200',
                                        ]"
                                    >
                                        Ketik Manual
                                    </button>
                                    <button
                                        type="button"
                                        @click="setGroupMode('auto')"
                                        :class="[
                                            'inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-bold transition-all cursor-pointer',
                                            groupMode === 'auto'
                                                ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] text-white shadow-xs'
                                                : 'text-[#562FD6] dark:text-[#A78BFA] hover:bg-white/70 dark:hover:bg-slate-700/70',
                                        ]"
                                    >
                                        <Sparkles class="w-3 h-3" />
                                        <span>Otomatis</span>
                                    </button>
                                </div>
                            </div>

                            <!-- Mode 1: Select existing MikroTik Group -->
                            <AppSelect
                                v-if="groupMode === 'select' && availableMtGroups.length > 0"
                                v-model="form.mikrotik_group"
                                :options="mtGroupOptions"
                                searchable
                                :search-placeholder="form.service_type === 'pppoe' ? 'Cari PPP Profile MikroTik...' : 'Cari Hotspot Profile MikroTik...'"
                                placeholder="Otomatis / Default"
                            />

                            <!-- Mode 2: Auto-create by System on Save -->
                            <div
                                v-else-if="groupMode === 'auto'"
                                class="rounded-xl border border-[#562FD6]/35 bg-[#562FD6]/[0.05] dark:bg-[#562FD6]/10 p-3.5 space-y-2.5"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="inline-flex items-center gap-1.5 text-xs font-bold text-[#4A24B7] dark:text-[#C4B5FD]">
                                        <Sparkles class="w-3.5 h-3.5 shrink-0" />
                                        <span>Dibuat otomatis oleh sistem saat Simpan Profile</span>
                                    </div>
                                    <span
                                        v-if="autoGroupTargetName"
                                        class="px-2 py-0.5 rounded-md text-[11px] font-mono font-semibold bg-[#562FD6]/12 text-[#4A24B7] dark:text-[#DDD6FE]"
                                    >
                                        {{ autoGroupTargetName }}
                                    </span>
                                </div>

                                <input
                                    v-model="form.mikrotik_group"
                                    type="text"
                                    :placeholder="systemAutoGroupPreview ? `Kosongkan = otomatis pakai '${systemAutoGroupPreview}'` : `Kosongkan = otomatis pakai '${form.service_type === 'pppoe' ? 'rad-pppoe' : 'rad-hs'}-{id}-NamaProfile'`"
                                    :class="inputBaseClass"
                                />

                                <p class="text-[11px] text-slate-600 dark:text-slate-300 leading-relaxed">
                                    Sistem akan otomatis membuat/memperbarui
                                    <code class="px-1 py-0.5 rounded bg-white/80 dark:bg-slate-800 font-mono text-[10px]">
                                        {{ form.service_type === 'pppoe' ? '/ppp/profile' : '/ip/hotspot/user/profile' }}
                                    </code>
                                    di semua router {{ form.service_type === 'pppoe' ? 'PPPoE' : 'Hotspot' }} aktif
                                    ({{ form.service_type === 'pppoe' ? 'ikut Local Address, Remote Pool & Only One' : 'Parent Queue default + ikut setting MAC Cookie' }}).
                                </p>
                            </div>

                            <!-- Mode 3: Manual Input -->
                            <input
                                v-else
                                v-model="form.mikrotik_group"
                                type="text"
                                :placeholder="form.service_type === 'pppoe' ? 'Contoh: Radius (nama PPP Profile di MikroTik)' : 'Contoh: Radius (nama Hotspot User Profile di MikroTik)'"
                                :class="inputBaseClass"
                            />

                            <p v-if="groupMode !== 'auto'" class="text-[11px] text-slate-500 dark:text-slate-400 mt-1.5 leading-relaxed">
                                Mengirim atribut <code class="px-1 py-0.5 rounded bg-slate-200/70 dark:bg-slate-800 font-mono text-[10px]">Mikrotik-Group</code> agar mewarisi {{ form.service_type === 'pppoe' ? 'Local Address, Remote Pool, Only One & Parent Queue' : 'Parent Queue & setting MAC Cookie' }}.
                            </p>
                        </div>

                        <!-- PPPoE-only Pool override fields -->
                        <div v-if="form.service_type === 'pppoe'" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                    Local Address <span class="font-normal text-slate-400">(Opsional)</span>
                                </label>
                                <input
                                    v-model="form.local_address"
                                    type="text"
                                    placeholder="Contoh: 100.64.0.1"
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                            </div>
                            <div>
                                <div class="flex items-center justify-between gap-2 mb-1.5">
                                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                                        Remote IP Pool <span class="font-normal text-slate-400">(Opsional)</span>
                                    </label>
                                    <button
                                        v-if="mikrotikIpPools.length > 0"
                                        type="button"
                                        @click="customPoolInput = !customPoolInput"
                                        class="text-[11px] font-semibold text-[#562FD6] dark:text-[#A78BFA] hover:underline cursor-pointer"
                                    >
                                        {{ customPoolInput ? 'Pilih MikroTik' : 'Ketik manual' }}
                                    </button>
                                </div>

                                <AppSelect
                                    v-if="!customPoolInput && mikrotikIpPools.length > 0"
                                    v-model="form.remote_pool"
                                    :options="ipPoolOptions"
                                    searchable
                                    search-placeholder="Cari IP Pool MikroTik..."
                                    placeholder="Ikut PPP Profile / Kosong"
                                />
                                <input
                                    v-else
                                    v-model="form.remote_pool"
                                    type="text"
                                    placeholder="Contoh: cgnat"
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                            </div>
                        </div>

                        <!-- Full MikroTik Rate Limit -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Rate Limit <span class="font-normal text-slate-400">(up/down + Burst/Priority/Limit-At)</span>
                            </label>
                            <input
                                v-model="form.rate_limit"
                                type="text"
                                placeholder="500M/500M 0/0 0/0 8/8 8 100M/100M"
                                :class="[inputBaseClass, 'font-mono']"
                            />
                            <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-1.5 leading-relaxed">
                                Format MikroTik: <code class="px-1 py-0.5 rounded bg-slate-200/70 dark:bg-slate-800 font-mono text-[10px]">max-limit [burst-limit burst-threshold burst-time priority limit-at]</code>
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Section 2 (Hotspot Only): Validity & MAC Cookie -->
                <div
                    v-if="form.service_type === 'hotspot'"
                    class="rounded-2xl border border-slate-200/80 dark:border-slate-800/90 bg-slate-50/70 dark:bg-[#0e1427]/70 p-4 sm:p-5 space-y-4"
                >
                    <div class="flex items-center gap-2.5">
                        <span class="w-6 h-6 rounded-lg bg-[#14C3D6]/15 text-[#0EA5B7] dark:text-[#14C3D6] text-xs font-bold flex items-center justify-center">2</span>
                        <span class="text-xs font-bold uppercase tracking-wider text-[#1B1642] dark:text-slate-100">
                            Masa Aktif &amp; MAC Cookie
                        </span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                        <div :class="form.expire_mode === 'unlimited' ? 'sm:col-span-12' : 'sm:col-span-7'">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Expired Mode
                            </label>
                            <AppSelect
                                v-model="form.expire_mode"
                                :options="expireModeOptions"
                            />
                        </div>

                        <div v-if="form.expire_mode !== 'unlimited'" class="sm:col-span-5">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Validity
                            </label>
                            <input
                                v-model="form.validity"
                                type="text"
                                placeholder="2h / 1d / 7d / 30d"
                                :class="[inputBaseClass, 'font-mono']"
                            />
                        </div>
                    </div>

                    <div
                        class="rounded-xl border transition-all p-3.5 space-y-3"
                        :class="
                            form.add_mac_cookie
                                ? 'border-amber-500/40 bg-amber-500/[0.06] dark:bg-amber-500/10'
                                : 'border-slate-200 dark:border-slate-800 bg-white dark:bg-[#141c33]'
                        "
                    >
                        <label class="flex items-start gap-2.5 text-xs font-semibold text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                            <input
                                v-model="form.add_mac_cookie"
                                type="checkbox"
                                class="mt-0.5 w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] focus:ring-[#562FD6]/30 shrink-0"
                            />
                            <Cookie class="w-4 h-4 text-amber-500 shrink-0 mt-0.5" />
                            <span class="leading-snug">Add MAC Cookie (Auto-relogin perangkat di MikroTik)</span>
                        </label>

                        <div v-if="form.add_mac_cookie" class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-amber-500/15">
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">MAC Cookie Timeout</label>
                                <input
                                    v-model="form.mac_cookie_timeout"
                                    type="text"
                                    required
                                    placeholder="3d 00:00:00"
                                    :class="[inputBaseClass, 'font-mono']"
                                />
                            </div>
                            <div class="flex items-center sm:items-end sm:pb-2.5">
                                <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer select-none">
                                    <input
                                        v-model="form.sync_mikrotik_cookie"
                                        type="checkbox"
                                        class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]"
                                    />
                                    <span>Sync ke semua MikroTik via API</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section 3: Sesi, Harga & Deskripsi -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800/90 bg-slate-50/70 dark:bg-[#0e1427]/70 p-4 sm:p-5 space-y-4">
                    <div class="flex items-center gap-2.5">
                        <span class="w-6 h-6 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-xs font-bold flex items-center justify-center">
                            {{ form.service_type === 'hotspot' ? '3' : '2' }}
                        </span>
                        <span class="text-xs font-bold uppercase tracking-wider text-[#1B1642] dark:text-slate-100">
                            Sesi, Harga &amp; Catatan
                        </span>
                    </div>

                    <div :class="form.service_type === 'pppoe' ? 'grid grid-cols-1 sm:grid-cols-2 gap-3.5' : 'grid grid-cols-1 sm:grid-cols-3 gap-3.5'">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                {{ form.service_type === 'pppoe' ? 'Only One / Max Session' : 'Shared Users' }}
                            </label>
                            <input
                                v-model.number="form.shared_users"
                                type="number"
                                min="1"
                                max="100"
                                required
                                :class="[inputBaseClass, 'font-mono']"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                {{ form.service_type === 'pppoe' ? 'Harga Bulanan' : 'Price (Modal)' }}
                            </label>
                            <input
                                v-model.number="form.price"
                                type="number"
                                min="0"
                                step="any"
                                required
                                :class="[inputBaseClass, 'font-mono']"
                            />
                        </div>
                        <div v-if="form.service_type === 'hotspot'">
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Selling Price (Jual)
                            </label>
                            <input
                                v-model.number="form.selling_price"
                                type="number"
                                min="0"
                                step="any"
                                required
                                :class="[inputBaseClass, 'font-mono']"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Description <span class="font-normal text-slate-400">(Opsional)</span>
                        </label>
                        <input
                            v-model="form.description"
                            type="text"
                            placeholder="Catatan singkat profil"
                            :class="inputBaseClass"
                        />
                    </div>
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
                        form="radius-profile-form"
                        :disabled="form.processing"
                        :class="[
                            'inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold text-white disabled:opacity-60 shadow-md transition-all cursor-pointer',
                            form.service_type === 'pppoe'
                                ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] shadow-[#562FD6]/25'
                                : 'bg-gradient-to-r from-[#14C3D6] to-[#0EA5B7] hover:from-[#10B2C4] hover:to-[#0C91A1] shadow-[#14C3D6]/25',
                        ]"
                    >
                        <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else class="w-4 h-4" />
                        <span>{{ editingProfile ? 'Simpan Perubahan' : 'Simpan Profile' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>
    </AppLayout>
</template>
