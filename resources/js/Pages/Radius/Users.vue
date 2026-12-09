<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowRightLeft,
    Check,
    Clock,
    Copy,
    Download,
    DownloadCloud,
    Edit3,
    Loader2,
    MessageCircle,
    Printer,
    QrCode,
    Receipt,
    RefreshCw,
    RotateCcw,
    Save,
    Search,
    Send,
    Server,
    Ticket,
    Trash2,
    UserPlus,
    Users,
    Wand2,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import TablePagination from '../../Components/TablePagination.vue';
import { buildHotspotLoginUrl, generateQrDataUrl } from '../../Utils/voucherRenderer';
import { getCsrfHeaders } from '../../Utils/csrf';
import { useConfirm } from '../../Composables/useConfirm';
import { useTablePagination } from '../../Composables/useTablePagination';
import { useToast } from '../../Composables/useToast';

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const props = defineProps({
    users: { type: Array, default: () => [] },
    batches: { type: Array, default: () => [] },
    packages: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    routers: { type: Array, default: () => [] },
    branding: { type: Object, default: () => ({ dns_name: 'hansnetwork.net', currency: 'Rp' }) },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    filters: { type: Object, default: () => ({ batch: '', profile: '', search: '' }) },
});

const search = ref(props.filters.search || '');
const selectedProfile = ref(props.filters.profile || '');
const selectedBatch = ref(props.filters.batch || '');
const batchSelectRef = ref(null);
const printWarning = ref('');
let warningTimer = null;

const showPrintWarning = (msg) => {
    printWarning.value = msg;
    toast.warning(msg, { title: 'Perhatian Cetak' });
    clearTimeout(warningTimer);
    warningTimer = setTimeout(() => {
        printWarning.value = '';
    }, 3500);
};

const showAddUserModal = ref(false);
const editingUser = ref(null);
const showGenerateModal = ref(false);
const checkingExpired = ref(false);
const qrModalUser = ref(null);
const qrModalImg = ref('');

// Import from MikroTik State
const showImportModal = ref(false);
const importRouterId = ref(props.routers[0]?.id ?? '');
const importLoading = ref(false);
const importSubmitting = ref(false);
const importError = ref('');
const importLoadedRouter = ref(null);
const importMtUsers = ref([]);
const importMtProfiles = ref([]);
const importMtComments = ref([]);
const importFilterProfile = ref('');
const importFilterComment = ref('');
const importSearch = ref('');
const importHideExisting = ref(true);
const importHideUsed = ref(false);
const importSelectedNames = ref([]);
const importVisibleLimit = ref(200);
const importTargetPackageId = ref(props.packages[0]?.id ?? '');
const importTargetProfile = ref(props.packages[0]?.name || 'default');
const importProfileMap = ref({});
const importBatchLabel = ref('');
const importSkipExisting = ref(true);
const importRemoveFromMikrotik = ref(false);

const EMPTY_IMPORT_COMMENT = '__empty__';
const normalizeImportComment = (raw) => {
    const trimmed = String(raw || '').trim();
    return trimmed !== '' ? trimmed : EMPTY_IMPORT_COMMENT;
};

const importCommentSearch = ref('');

const importSelectedSet = computed(() => new Set(importSelectedNames.value));

const importRouterOptions = computed(() =>
    props.routers.map((r) => ({
        value: r.id,
        label: r.name,
        badge: r.host,
    }))
);

const importMtProfileOptions = computed(() => [
    { value: '', label: 'Semua Profile MikroTik' },
    ...importMtProfiles.value.map((p) => ({ value: p, label: p })),
]);

// Users matching visibility checkboxes & profile filter (used for Comment group chips)
const importEligibleUsers = computed(() =>
    importMtUsers.value.filter((u) => {
        if (importHideExisting.value && u.already_exists) return false;
        if (importHideUsed.value && u.is_used) return false;
        if (importFilterProfile.value && u.profile !== importFilterProfile.value) return false;
        return true;
    })
);

// Group eligible users by MikroTik comment so users can pick 1 or more comments with 1 click
const importCommentGroups = computed(() => {
    const groups = new Map();
    const sel = importSelectedSet.value;

    for (const u of importEligibleUsers.value) {
        const key = normalizeImportComment(u.comment);
        if (!groups.has(key)) {
            groups.set(key, {
                key,
                label: key === EMPTY_IMPORT_COMMENT ? 'Tanpa Comment' : key,
                usernames: [],
                selectedCount: 0,
            });
        }
        const g = groups.get(key);
        g.usernames.push(u.username);
        if (sel.has(u.username)) {
            g.selectedCount++;
        }
    }

    return Array.from(groups.values())
        .map((g) => ({
            ...g,
            count: g.usernames.length,
            allSelected: g.usernames.length > 0 && g.selectedCount === g.usernames.length,
            partial: g.selectedCount > 0 && g.selectedCount < g.usernames.length,
        }))
        .sort((a, b) => {
            if (a.key === EMPTY_IMPORT_COMMENT) return 1;
            if (b.key === EMPTY_IMPORT_COMMENT) return -1;
            return a.label.localeCompare(b.label);
        });
});

const visibleImportCommentGroups = computed(() => {
    const q = importCommentSearch.value.trim().toLowerCase();
    if (!q) return importCommentGroups.value;
    return importCommentGroups.value.filter((g) => g.label.toLowerCase().includes(q));
});

const importMtCommentOptions = computed(() => [
    { value: '', label: 'Semua Comment MikroTik' },
    ...importCommentGroups.value.map((g) => ({
        value: g.key,
        label: g.label,
        badge: `${g.count} user`,
    })),
]);

const importTargetPackageOptions = computed(() =>
    props.packages.map((p) => ({
        value: p.id,
        label: p.name,
        badge: p.validity || 'Unlimited',
        description: p.rate_limit || '',
    }))
);

// Distinct MikroTik profiles present among currently selected users (for per-profile RADIUS mapping)
const selectedMtProfileGroups = computed(() => {
    const selectedSet = new Set(importSelectedNames.value);
    const counts = {};
    for (const u of importMtUsers.value) {
        if (!selectedSet.has(u.username)) continue;
        const prof = u.profile || 'default';
        counts[prof] = (counts[prof] || 0) + 1;
    }
    return Object.entries(counts)
        .sort((a, b) => a[0].localeCompare(b[0]))
        .map(([mtProfile, count]) => ({ mtProfile, count }));
});

const applyGlobalPackageToAllProfiles = (pkgId) => {
    const pkg = props.packages.find((p) => Number(p.id) === Number(pkgId));
    if (!pkg) return;
    importTargetProfile.value = pkg.name;
    const nextMap = { ...importProfileMap.value };
    for (const p of importMtProfiles.value) {
        nextMap[p] = pkg.id;
    }
    importProfileMap.value = nextMap;
};

watch(importTargetPackageId, (pkgId) => {
    applyGlobalPackageToAllProfiles(pkgId);
});

const filteredImportUsers = computed(() => {
    const q = importSearch.value.trim().toLowerCase();
    return importEligibleUsers.value.filter((u) => {
        if (importFilterComment.value && normalizeImportComment(u.comment) !== importFilterComment.value) return false;
        if (!q) return true;
        return (
            (u.username || '').toLowerCase().includes(q) ||
            (u.profile || '').toLowerCase().includes(q) ||
            (u.comment || '').toLowerCase().includes(q)
        );
    });
});

const visibleImportUsers = computed(() => filteredImportUsers.value.slice(0, importVisibleLimit.value));

const allFilteredImportSelected = computed(() => {
    if (filteredImportUsers.value.length === 0) return false;
    const set = importSelectedSet.value;
    return filteredImportUsers.value.every((u) => set.has(u.username));
});

const toggleImportCommentGroup = (group) => {
    const currentSet = new Set(importSelectedNames.value);
    if (group.allSelected) {
        for (const uname of group.usernames) {
            currentSet.delete(uname);
        }
    } else {
        for (const uname of group.usernames) {
            currentSet.add(uname);
        }
    }
    importSelectedNames.value = Array.from(currentSet);
};

const clearAllImportSelection = () => {
    importSelectedNames.value = [];
};

watch([importHideExisting, importHideUsed], () => {
    if (importSelectedNames.value.length === 0) return;
    const hidden = new Set(
        importMtUsers.value
            .filter((u) => (importHideExisting.value && u.already_exists) || (importHideUsed.value && u.is_used))
            .map((u) => u.username)
    );
    if (hidden.size > 0) {
        importSelectedNames.value = importSelectedNames.value.filter((name) => !hidden.has(name));
    }
});

const toggleSelectAllImport = () => {
    const currentSet = new Set(importSelectedNames.value);
    if (allFilteredImportSelected.value) {
        for (const u of filteredImportUsers.value) {
            currentSet.delete(u.username);
        }
    } else {
        for (const u of filteredImportUsers.value) {
            currentSet.add(u.username);
        }
    }
    importSelectedNames.value = Array.from(currentSet);
};

const toggleImportUser = (username) => {
    const idx = importSelectedNames.value.indexOf(username);
    if (idx >= 0) {
        importSelectedNames.value.splice(idx, 1);
    } else {
        importSelectedNames.value.push(username);
    }
};

const openImportModal = () => {
    importError.value = '';
    importMtUsers.value = [];
    importMtProfiles.value = [];
    importMtComments.value = [];
    importLoadedRouter.value = null;
    importSelectedNames.value = [];
    importVisibleLimit.value = 200;
    importFilterProfile.value = '';
    importFilterComment.value = '';
    importCommentSearch.value = '';
    importSearch.value = '';
    importBatchLabel.value = '';
    importProfileMap.value = {};
    importSkipExisting.value = true;
    importRemoveFromMikrotik.value = false;
    importRouterId.value = props.routers[0]?.id ?? '';
    importTargetPackageId.value = props.packages[0]?.id ?? '';
    importTargetProfile.value = props.packages[0]?.name || 'default';
    showImportModal.value = true;
};

const fetchMikrotikHotspotUsers = async () => {
    if (!importRouterId.value) {
        toast.warning('Pilih router MikroTik terlebih dahulu.');
        return;
    }
    importLoading.value = true;
    importError.value = '';
    importSelectedNames.value = [];
    importVisibleLimit.value = 200;
    importFilterProfile.value = '';
    importFilterComment.value = '';
    importCommentSearch.value = '';
    importSearch.value = '';
    try {
        const res = await fetch('/radius/users/import-mikrotik/preview', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...getCsrfHeaders(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({ router_id: Number(importRouterId.value) }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            importError.value = data.message || 'Gagal membaca daftar user Hotspot dari MikroTik.';
            importMtUsers.value = [];
            return;
        }
        importLoadedRouter.value = data.router;
        importMtUsers.value = data.users || [];
        importMtProfiles.value = data.profiles || [];
        importMtComments.value = data.comments || [];

        // Initialize per-MikroTik-profile mapping (auto-match by name if identical, else default RADIUS profile)
        const defaultPkgId = importTargetPackageId.value || props.packages[0]?.id || '';
        const mapInit = {};
        for (const mtProf of importMtProfiles.value) {
            const matched = props.packages.find(
                (p) => String(p.name || '').toLowerCase() === String(mtProf || '').toLowerCase()
            );
            mapInit[mtProf] = matched ? matched.id : defaultPkgId;
        }
        importProfileMap.value = mapInit;

        // Do NOT auto-select all users — let admin pick per Comment or per User
        importSelectedNames.value = [];

        if (importMtUsers.value.length === 0) {
            toast.info('Tidak ada user Hotspot lokal di router MikroTik ini.');
        } else {
            toast.success(`Ditemukan ${importMtUsers.value.length} user Hotspot di ${data.router?.name}. Silakan pilih Comment atau user yang ingin diimpor.`);
        }
    } catch {
        importError.value = 'Gagal menghubungi server untuk mengambil user MikroTik.';
    } finally {
        importLoading.value = false;
    }
};

const submitImportFromMikrotik = () => {
    const selectedSet = new Set(importSelectedNames.value);
    const payloadUsers = importMtUsers.value
        .filter((u) => selectedSet.has(u.username))
        .map((u) => ({
            mikrotik_id: u.id || null,
            username: u.username,
            password: u.password || '',
            mt_profile: u.profile || 'default',
            comment: u.comment || '',
            limit_uptime: u.limit_uptime || null,
        }));

    if (payloadUsers.length === 0) {
        toast.warning('Pilih minimal 1 user Hotspot untuk diimpor.');
        return;
    }

    const cleanProfileMap = {};
    for (const [mtProf, pkgId] of Object.entries(importProfileMap.value || {})) {
        if (pkgId) {
            cleanProfileMap[mtProf] = Number(pkgId);
        }
    }

    importSubmitting.value = true;
    router.post(
        '/radius/users/import-mikrotik',
        {
            router_id: Number(importRouterId.value),
            service_package_id: importTargetPackageId.value ? Number(importTargetPackageId.value) : null,
            profile: importTargetProfile.value || 'default',
            profile_map: cleanProfileMap,
            batch_label: importBatchLabel.value.trim() || null,
            skip_existing: importSkipExisting.value,
            remove_from_mikrotik: importRemoveFromMikrotik.value,
            users: payloadUsers,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                showImportModal.value = false;
            },
            onFinish: () => {
                importSubmitting.value = false;
            },
        }
    );
};

// Bulk Profile Update State (by Comment or existing Profile)
const showBulkProfileModal = ref(false);
const bulkProfileMode = ref('comment'); // 'comment' | 'profile'
const bulkSelectedComments = ref([]);
const bulkSelectedProfiles = ref([]);
const bulkSourceSearch = ref('');
const bulkTargetPackageId = ref(props.packages[0]?.id ?? '');
const bulkOnlyUnused = ref(false);
const bulkSubmitting = ref(false);

const normalizeBulkComment = (raw) => {
    const trimmed = String(raw || '').trim();
    return trimmed !== '' && trimmed !== '-' ? trimmed : EMPTY_IMPORT_COMMENT;
};

const normalizeBulkProfile = (raw) => {
    const trimmed = String(raw || '').trim();
    return trimmed !== '' && trimmed !== '-' ? trimmed : EMPTY_IMPORT_COMMENT;
};

const bulkTrackedUsers = computed(() =>
    props.users.filter((u) => u.id !== null && u.id !== undefined)
);

const bulkEligibleUsers = computed(() =>
    bulkOnlyUnused.value
        ? bulkTrackedUsers.value.filter((u) => !u.is_used)
        : bulkTrackedUsers.value
);

const bulkCommentGroups = computed(() => {
    const map = new Map();
    for (const u of bulkEligibleUsers.value) {
        const key = normalizeBulkComment(u.comment);
        if (!map.has(key)) {
            map.set(key, {
                key,
                label: key === EMPTY_IMPORT_COMMENT ? 'Tanpa Comment' : key,
                count: 0,
            });
        }
        map.get(key).count++;
    }
    return Array.from(map.values()).sort((a, b) => {
        if (a.key === EMPTY_IMPORT_COMMENT) return 1;
        if (b.key === EMPTY_IMPORT_COMMENT) return -1;
        return a.label.localeCompare(b.label);
    });
});

const bulkProfileGroups = computed(() => {
    const map = new Map();
    for (const u of bulkEligibleUsers.value) {
        const key = normalizeBulkProfile(u.profile);
        if (!map.has(key)) {
            map.set(key, {
                key,
                label: key === EMPTY_IMPORT_COMMENT ? 'Tanpa Profile' : key,
                count: 0,
            });
        }
        map.get(key).count++;
    }
    return Array.from(map.values()).sort((a, b) => {
        if (a.key === EMPTY_IMPORT_COMMENT) return 1;
        if (b.key === EMPTY_IMPORT_COMMENT) return -1;
        return a.label.localeCompare(b.label);
    });
});

const activeBulkGroups = computed(() =>
    bulkProfileMode.value === 'comment' ? bulkCommentGroups.value : bulkProfileGroups.value
);

const visibleBulkGroups = computed(() => {
    const q = bulkSourceSearch.value.trim().toLowerCase();
    if (!q) return activeBulkGroups.value;
    return activeBulkGroups.value.filter((g) => g.label.toLowerCase().includes(q));
});

const activeBulkSelectedKeys = computed(() =>
    bulkProfileMode.value === 'comment' ? bulkSelectedComments.value : bulkSelectedProfiles.value
);

const bulkAffectedCount = computed(() => {
    const sel = new Set(activeBulkSelectedKeys.value);
    if (sel.size === 0) return 0;
    let total = 0;
    for (const g of activeBulkGroups.value) {
        if (sel.has(g.key)) {
            total += g.count;
        }
    }
    return total;
});

const bulkSelectedTargetPackage = computed(() =>
    props.packages.find((p) => Number(p.id) === Number(bulkTargetPackageId.value)) || null
);

const toggleBulkSourceKey = (key) => {
    const list = bulkProfileMode.value === 'comment' ? bulkSelectedComments : bulkSelectedProfiles;
    const idx = list.value.indexOf(key);
    if (idx >= 0) {
        list.value.splice(idx, 1);
    } else {
        list.value.push(key);
    }
};

const selectAllVisibleBulkGroups = () => {
    const list = bulkProfileMode.value === 'comment' ? bulkSelectedComments : bulkSelectedProfiles;
    const set = new Set(list.value);
    for (const g of visibleBulkGroups.value) {
        set.add(g.key);
    }
    list.value = Array.from(set);
};

const clearBulkSelection = () => {
    if (bulkProfileMode.value === 'comment') {
        bulkSelectedComments.value = [];
    } else {
        bulkSelectedProfiles.value = [];
    }
};

const openBulkProfileModal = () => {
    bulkSourceSearch.value = '';
    bulkOnlyUnused.value = false;
    bulkTargetPackageId.value = props.packages[0]?.id ?? '';
    bulkSelectedComments.value = [];
    bulkSelectedProfiles.value = [];

    if (selectedBatch.value) {
        bulkProfileMode.value = 'comment';
        // Pre-select comments belonging to the active batch filter
        const matchingComments = new Set();
        for (const u of bulkTrackedUsers.value) {
            if (u.batch_code === selectedBatch.value || u.comment === selectedBatch.value) {
                matchingComments.add(normalizeBulkComment(u.comment));
            }
        }
        bulkSelectedComments.value = Array.from(matchingComments);
    } else if (selectedProfile.value) {
        bulkProfileMode.value = 'profile';
        bulkSelectedProfiles.value = [selectedProfile.value];
    } else {
        bulkProfileMode.value = 'comment';
    }

    showBulkProfileModal.value = true;
};

const submitBulkProfileUpdate = () => {
    const keys = activeBulkSelectedKeys.value;
    if (keys.length === 0) {
        toast.warning(
            bulkProfileMode.value === 'comment'
                ? 'Pilih minimal 1 Comment terlebih dahulu.'
                : 'Pilih minimal 1 Profile lama terlebih dahulu.'
        );
        return;
    }
    if (!bulkTargetPackageId.value) {
        toast.warning('Pilih Profile RADIUS tujuan terlebih dahulu.');
        return;
    }

    bulkSubmitting.value = true;
    const payload = {
        mode: bulkProfileMode.value,
        target_package_id: Number(bulkTargetPackageId.value),
        only_unused: bulkOnlyUnused.value,
    };
    if (bulkProfileMode.value === 'comment') {
        payload.source_comments = bulkSelectedComments.value;
    } else {
        payload.source_profiles = bulkSelectedProfiles.value;
    }

    router.post('/radius/users/bulk-profile', payload, {
        preserveScroll: true,
        onSuccess: () => {
            showBulkProfileModal.value = false;
        },
        onError: (errors) => {
            const firstErr = Object.values(errors || {})[0];
            toast.error(firstErr ? String(firstErr) : 'Gagal mengubah profile masal. Periksa pilihan Anda.');
        },
        onFinish: () => {
            bulkSubmitting.value = false;
        },
    });
};

// Share to WhatsApp State (supports single voucher & batch share)
const showWaModal = ref(false);
const waShareMode = ref('single'); // 'single' | 'batch'
const waTargetUsers = ref([]);
const waPhone = ref('');
const waIncludeLink = ref(true);
const waIncludePrice = ref(true);
const waMessage = ref('');
const waCopied = ref(false);

const formatPriceId = (val) => {
    const num = Number(val || 0);
    if (num <= 0) return '';
    const currency = props.branding?.currency || 'Rp';
    return `${currency} ${num.toLocaleString('id-ID')}`;
};

const normalizeWaPhone = (raw) => {
    let digits = String(raw || '').replace(/[^0-9]/g, '');
    if (!digits) return '';
    if (digits.startsWith('0')) {
        digits = '62' + digits.slice(1);
    } else if (digits.startsWith('8')) {
        digits = '62' + digits;
    }
    return digits;
};

const buildWaMessage = () => {
    const hotspotName = props.branding?.hotspot_name || 'Wi-Fi Hotspot';
    const dnsName = props.branding?.dns_name || 'hotspot.local';
    const items = waTargetUsers.value || [];

    if (items.length === 0) {
        waMessage.value = '';
        return;
    }

    if (waShareMode.value === 'single') {
        const u = items[0];
        const isVoucher = u.user_mode === 'vc' || u.username === u.password;
        const lines = [
            `*${hotspotName}*`,
            '━━━━━━━━━━━━━━━━━━',
            'Detail Akses Wi-Fi Hotspot:',
            '',
        ];

        if (isVoucher) {
            lines.push(`Kode Voucher : *${u.username}*`);
        } else {
            lines.push(`Username     : *${u.username}*`);
            lines.push(`Password     : *${u.password}*`);
        }

        if (u.profile && u.profile !== '-') {
            lines.push(`Paket        : ${u.profile}`);
        }
        if (u.validity) {
            lines.push(`Masa Aktif   : ${u.validity}`);
        }
        if (u.rate_limit) {
            lines.push(`Kecepatan    : ${String(u.rate_limit).split(/\s+/)[0]}`);
        }
        if (waIncludePrice.value && Number(u.price || 0) > 0) {
            lines.push(`Harga        : ${formatPriceId(u.price)}`);
        }

        if (waIncludeLink.value) {
            const loginUrl = buildHotspotLoginUrl(dnsName, u.username, u.password);
            lines.push('', 'Login Otomatis (setelah konek Wi-Fi):', loginUrl);
        }

        lines.push('', 'Terima kasih telah menggunakan layanan kami.');
        waMessage.value = lines.join('\n');
        return;
    }

    // Batch mode (clean numbered list for reseller / customer)
    const first = items[0];
    const lines = [
        `*${hotspotName}* — Daftar Voucher`,
        selectedBatch.value ? `Batch: ${selectedBatch.value}` : '',
        first?.profile && first.profile !== '-' ? `Paket: *${first.profile}*${first.validity ? ` (${first.validity})` : ''}` : '',
        waIncludePrice.value && Number(first?.price || 0) > 0 ? `Harga: ${formatPriceId(first.price)} / voucher` : '',
        '━━━━━━━━━━━━━━━━━━',
    ].filter(Boolean);

    items.forEach((u, i) => {
        const isVoucher = u.user_mode === 'vc' || u.username === u.password;
        if (isVoucher) {
            lines.push(`${i + 1}. *${u.username}*`);
        } else {
            lines.push(`${i + 1}. User: *${u.username}* | Pass: *${u.password}*`);
        }
    });

    if (waIncludeLink.value && dnsName) {
        lines.push('', `Portal Login: http://${dnsName}`);
    }

    waMessage.value = lines.join('\n');
};

watch([waIncludeLink, waIncludePrice], () => {
    if (showWaModal.value) {
        buildWaMessage();
    }
});

const openWhatsAppSingle = (u) => {
    waShareMode.value = 'single';
    waTargetUsers.value = [u];
    waPhone.value = '';
    waCopied.value = false;
    buildWaMessage();
    showWaModal.value = true;
};

const openWhatsAppBatch = () => {
    if (!selectedBatch.value) {
        showPrintWarning('Silakan pilih salah satu Comment / Batch terlebih dahulu sebelum membagikan ke WhatsApp.');
        batchSelectRef.value?.focus();
        return;
    }
    const unused = filteredUsers.value.filter((u) => !u.is_used);
    if (unused.length === 0) {
        toast.warning('Semua voucher pada batch ini sudah terpakai.');
        return;
    }
    if (unused.length > 50) {
        toast.info(`Menampilkan 50 voucher pertama dari ${unused.length} voucher agar muat di pesan WhatsApp.`);
    }
    waShareMode.value = 'batch';
    waTargetUsers.value = unused.slice(0, 50);
    waPhone.value = '';
    waCopied.value = false;
    buildWaMessage();
    showWaModal.value = true;
};

const copyWaMessage = async () => {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(waMessage.value);
        } else {
            const ta = document.createElement('textarea');
            ta.value = waMessage.value;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-9999px';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
        }
        waCopied.value = true;
        toast.success('Pesan WhatsApp berhasil disalin.');
        setTimeout(() => {
            waCopied.value = false;
        }, 1800);
    } catch {
        toast.error('Gagal menyalin pesan.');
    }
};

const openWhatsAppLink = () => {
    if (!waMessage.value.trim()) return;
    const phone = normalizeWaPhone(waPhone.value);
    const encoded = encodeURIComponent(waMessage.value);
    const url = phone
        ? `https://wa.me/${phone}?text=${encoded}`
        : `https://wa.me/?text=${encoded}`;
    window.open(url, '_blank', 'noopener,noreferrer');
};

// Single Add / Edit User Form
const addUserForm = useForm({
    original_username: '',
    username: '',
    password: '',
    profile: props.packages[0]?.name || '',
    comment: '',
});

// Batch Generate Form
const genForm = useForm({
    qty: 10,
    user_mode: 'vc',
    prefix: '',
    length: 6,
    charset: 'num',
    router_id: props.routers[0]?.id ?? '',
    service_package_id: props.packages[0]?.id ?? '',
    profile: props.packages[0]?.name || '',
    validity: props.packages[0]?.validity || '1d',
    rate_limit: props.packages[0]?.rate_limit || '',
    price: Number(props.packages[0]?.selling_price ?? 0),
    comment: '',
});

watch(
    () => genForm.service_package_id,
    (pkgId) => {
        const pkg = props.packages.find((p) => Number(p.id) === Number(pkgId));
        if (!pkg) return;
        genForm.profile = pkg.name;
        genForm.validity = pkg.validity || '1d';
        genForm.rate_limit = pkg.rate_limit || '';
        genForm.price = Number(pkg.selling_price || pkg.price || 0);
    }
);

const filteredUsers = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.users.filter((u) => {
        if (selectedProfile.value && u.profile !== selectedProfile.value) return false;
        if (!q) return true;
        return (
            (u.username || '').toLowerCase().includes(q) ||
            (u.profile || '').toLowerCase().includes(q) ||
            (u.comment || '').toLowerCase().includes(q)
        );
    });
});

const {
    currentPage,
    perPage,
    paginatedItems: paginatedUsers,
} = useTablePagination('users', filteredUsers, {
    defaultPerPage: 25,
    resetOn: [search, selectedProfile, selectedBatch],
});

const unsyncedCount = computed(() => props.users.filter((u) => !u.synced_to_radius).length);

const hasActiveFilters = computed(() =>
    Boolean(
        search.value.trim() ||
        selectedProfile.value ||
        selectedBatch.value ||
        props.filters.search ||
        props.filters.profile ||
        props.filters.batch
    )
);

const applyServerFilter = () => {
    router.get(
        '/radius/users',
        {
            batch: selectedBatch.value || undefined,
            profile: selectedProfile.value || undefined,
            search: search.value.trim() || undefined,
        },
        { preserveState: true, preserveScroll: true }
    );
};

const resetFilters = () => {
    search.value = '';
    selectedProfile.value = '';
    selectedBatch.value = '';
    router.get('/radius/users', {}, { preserveState: true, preserveScroll: true });
};

const openPrintSheet = ({ template = 'default', qr = true, user = null } = {}) => {
    const params = new URLSearchParams({
        template,
        qr: qr ? '1' : '0',
    });

    if (user) {
        if (user.is_used) {
            showPrintWarning(`Voucher "${user.username}" sudah terpakai dan tidak boleh dicetak.`);
            return;
        }
        params.set('username', user.username);
    } else {
        if (!selectedBatch.value) {
            showPrintWarning('Silakan pilih Comment / Batch terlebih dahulu sebelum mencetak voucher.');
            batchSelectRef.value?.focus();
            return;
        }
        const unusedInBatch = filteredUsers.value.filter((u) => !u.is_used);
        if (unusedInBatch.length === 0) {
            showPrintWarning('Semua voucher pada batch ini sudah terpakai sehingga tidak dapat dicetak.');
            return;
        }
        params.set('batch', selectedBatch.value);
    }

    window.open(`/radius/vouchers/print?${params.toString()}`, '_blank');
};

const downloadCsv = () => {
    const params = new URLSearchParams();
    if (selectedBatch.value) params.set('batch', selectedBatch.value);
    if (selectedProfile.value) params.set('profile', selectedProfile.value);
    window.location.href = `/radius/users/export-csv?${params.toString()}`;
};

const runCheckExpired = () => {
    checkingExpired.value = true;
    router.post('/radius/users/check-expired', {}, {
        preserveScroll: true,
        onFinish: () => {
            checkingExpired.value = false;
        },
    });
};

const syncToRadius = () => {
    router.post('/radius/vouchers/sync', { batch: selectedBatch.value || '' }, { preserveScroll: true });
};

const openAddUserModal = () => {
    editingUser.value = null;
    addUserForm.clearErrors();
    addUserForm.original_username = '';
    addUserForm.username = '';
    addUserForm.password = '';
    addUserForm.profile = props.packages[0]?.name || '';
    addUserForm.comment = '';
    showAddUserModal.value = true;
};

const openEditUserModal = (user) => {
    editingUser.value = user;
    addUserForm.clearErrors();
    addUserForm.original_username = user.username || '';
    addUserForm.username = user.username || '';
    addUserForm.password = user.password || '';
    addUserForm.profile = user.profile && user.profile !== '-' && user.profile !== 'default' ? user.profile : '';
    addUserForm.comment = user.comment && user.comment !== '-' ? user.comment : '';
    showAddUserModal.value = true;
};

const submitAddUser = () => {
    if (editingUser.value) {
        const targetUrl = editingUser.value.id
            ? `/radius/vouchers/${editingUser.value.id}`
            : '/radius/users/by-username';
        addUserForm.put(targetUrl, {
            preserveScroll: true,
            onSuccess: () => {
                showAddUserModal.value = false;
                editingUser.value = null;
            },
        });
    } else {
        addUserForm.post('/radius/users/single', {
            preserveScroll: true,
            onSuccess: () => {
                showAddUserModal.value = false;
                addUserForm.reset('username', 'password', 'comment');
            },
        });
    }
};

const submitGenerate = () => {
    genForm.post('/radius/vouchers/generate', {
        preserveScroll: true,
        onSuccess: () => {
            showGenerateModal.value = false;
        },
    });
};

const deleteUser = async (user) => {
    const ok = await confirmDialog({
        title: 'Hapus RADIUS User?',
        message: 'User akan dihapus dari daftar voucher dan tabel autentikasi FreeRADIUS.',
        detail: `${user.username} (${user.profile})`,
        confirmText: 'Ya, Hapus User',
        variant: 'danger',
    });
    if (!ok) return;
    if (user.id) {
        router.delete(`/radius/vouchers/${user.id}`, { preserveScroll: true });
    } else {
        router.delete('/radius/users/by-username', {
            data: { username: user.username },
            preserveScroll: true,
        });
    }
};

const deleteBatch = async () => {
    if (!selectedBatch.value) return;
    const ok = await confirmDialog({
        title: 'Hapus Seluruh Batch?',
        message: 'Semua user/voucher dalam batch ini akan dihapus permanen dari database dan FreeRADIUS.',
        detail: selectedBatch.value,
        confirmText: 'Ya, Hapus Batch',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete('/radius/vouchers/batch', {
        data: { batch_code: selectedBatch.value },
        preserveScroll: true,
    });
};

const openQuickQr = async (user) => {
    qrModalUser.value = user;
    const url = buildHotspotLoginUrl(props.branding.dns_name, user.username, user.password);
    qrModalImg.value = await generateQrDataUrl(url, 280);
};

const filterProfileOptions = computed(() => [
    { value: '', label: 'All Profiles' },
    ...props.packages.map((p) => ({
        value: p.name,
        label: p.name,
        badge: p.validity || '',
    })),
]);

const batchFilterOptions = computed(() => [
    { value: '', label: 'Pilih Comment / Batch' },
    ...props.batches.map((b) => ({
        value: b.batch_code,
        label: b.comment || b.batch_code,
        badge: `${b.total}`,
        description: b.comment && b.comment !== b.batch_code ? b.batch_code : '',
    })),
]);

const addUserProfileOptions = computed(() => {
    const base = [
        { value: '', label: 'Tanpa Profile', description: 'Gunakan konfigurasi default' },
        ...props.packages.map((p) => ({
            value: p.name,
            label: p.name,
            badge: p.validity || '-',
            description: p.rate_limit || 'Unlimited',
        })),
    ];

    const current = addUserForm.profile;
    if (current && !base.some((o) => o.value === current)) {
        base.push({ value: current, label: current, description: 'Profile saat ini' });
    }

    return base;
});

const genUserModeOptions = [
    { value: 'vc', label: 'Username = Password', description: '1 kode untuk login voucher' },
    { value: 'up', label: 'Username & Password', description: 'Username dan password terpisah' },
];

const genCharsetOptions = [
    { value: 'num', label: 'Numbers Only (1234)' },
    { value: 'alnum', label: 'Mix Uppercase + Num' },
    { value: 'lower', label: 'Lowercase (abcd)' },
    { value: 'upper', label: 'Uppercase (ABCD)' },
];

const genProfileOptions = computed(() => [
    { value: '', label: 'Pilih Profile' },
    ...props.packages.map((p) => ({
        value: p.id,
        label: p.name,
        badge: p.validity || '-',
        description: `${props.branding.currency} ${Number(p.selling_price || 0).toLocaleString('id-ID')}`,
    })),
]);
</script>

<template>
    <Head title="RADIUS Users &amp; Generate" />

    <AppLayout title="RADIUS Users">
        <div class="space-y-4">
            <!-- Warning if FreeRADIUS DB offline -->
            <div
                v-if="!radiusConnected"
                class="rounded-2xl border border-amber-200 dark:border-amber-800/80 bg-amber-50/90 dark:bg-amber-950/40 px-4 py-3 flex items-start gap-3 text-xs text-amber-800 dark:text-amber-300"
            >
                <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5 text-amber-500" />
                <div>
                    <span class="font-bold">Database FreeRADIUS (`radius`) belum terhubung:</span>
                    {{ radiusError }} — User/voucher tetap bisa digenerate dan dicetak, lalu tekan <strong>Sync RADIUS</strong> saat koneksi tersedia.
                </div>
            </div>

            <!-- Main Card (Airnow Surface + RADIUS Users List) -->
            <div class="air-card overflow-hidden">
                <!-- Card Header -->
                <div class="px-6 py-5 border-b border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#14C3D6]/15 text-[#0FA8B9] dark:text-[#22D3EE] flex items-center justify-center">
                            <Users class="w-4 h-4" />
                        </div>
                        <h2 class="text-base font-bold text-[#1B1642] dark:text-white">
                            RADIUS Users Hotspot ({{ filteredUsers.length }})
                        </h2>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-if="unsyncedCount > 0"
                            type="button"
                            @click="syncToRadius"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-semibold bg-amber-500/15 hover:bg-amber-500/25 text-amber-600 dark:text-amber-300 border border-amber-500/30 cursor-pointer"
                        >
                            <RefreshCw class="w-3.5 h-3.5" />
                            <span>Sync RADIUS ({{ unsyncedCount }})</span>
                        </button>

                        <button
                            type="button"
                            :disabled="bulkTrackedUsers.length === 0 || packages.length === 0"
                            @click="openBulkProfileModal"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-bold border border-cyan-500/35 bg-cyan-500/10 hover:bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 disabled:opacity-50 transition-colors cursor-pointer"
                            title="Ubah profile banyak user sekaligus berdasarkan Comment atau Profile lama"
                        >
                            <ArrowRightLeft class="w-3.5 h-3.5" />
                            <span>Ubah Profile Masal</span>
                        </button>

                        <button
                            type="button"
                            :disabled="routers.length === 0"
                            @click="openImportModal"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl text-xs font-bold border border-[#562FD6]/30 bg-[#562FD6]/10 hover:bg-[#562FD6]/15 text-[#562FD6] dark:text-[#C4B5FD] disabled:opacity-50 transition-colors cursor-pointer"
                            title="Import user Hotspot langsung dari Router MikroTik"
                        >
                            <DownloadCloud class="w-3.5 h-3.5" />
                            <span>Import MikroTik</span>
                        </button>

                        <button
                            type="button"
                            @click="openAddUserModal"
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-lg shadow-[#562FD6]/25 cursor-pointer"
                        >
                            <UserPlus class="w-3.5 h-3.5" />
                            <span>Add User</span>
                        </button>

                        <button
                            type="button"
                            @click="showGenerateModal = true"
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl text-xs font-bold bg-gradient-to-r from-[#14C3D6] to-[#0EA5B7] hover:brightness-105 text-white shadow-lg shadow-[#14C3D6]/25 cursor-pointer"
                        >
                            <Wand2 class="w-3.5 h-3.5" />
                            <span>Generate Vouchers</span>
                        </button>
                    </div>
                </div>

                <!-- Row 1: Search, Filters & Maintenance Tools -->
                <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-800/70 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                    <!-- Left: Search + Profile + Batch on one clean row -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 lg:flex lg:items-center gap-2.5 flex-1 min-w-0">
                        <div class="relative lg:w-56">
                            <Search class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                v-model="search"
                                type="text"
                                placeholder="Cari user, profile, comment..."
                                class="w-full pl-8 pr-3 py-2 rounded-xl text-xs border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#1a2238] text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                            />
                        </div>

                        <div class="lg:w-44">
                            <AppSelect
                                v-model="selectedProfile"
                                :options="filterProfileOptions"
                                size="sm"
                                searchable
                                search-placeholder="Cari profile..."
                                :menu-min-width="210"
                                trigger-class="!py-2 !bg-slate-50 dark:!bg-[#1a2238]"
                                @change="applyServerFilter"
                            />
                        </div>

                        <div class="flex items-center gap-1.5 lg:w-60">
                            <div class="flex-1 min-w-0">
                                <AppSelect
                                    ref="batchSelectRef"
                                    v-model="selectedBatch"
                                    :options="batchFilterOptions"
                                    size="sm"
                                    searchable
                                    search-placeholder="Cari comment / batch..."
                                    :warning="Boolean(printWarning && !selectedBatch)"
                                    :menu-min-width="240"
                                    trigger-class="!py-2 !bg-slate-50 dark:!bg-[#1a2238]"
                                    @change="applyServerFilter"
                                />
                            </div>

                            <button
                                v-if="selectedBatch"
                                type="button"
                                @click="deleteBatch"
                                class="p-2 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/15 hover:bg-rose-100 dark:hover:bg-rose-500/25 text-rose-600 dark:text-rose-400 transition-colors cursor-pointer shrink-0"
                                title="Hapus seluruh batch ini"
                            >
                                <Trash2 class="w-3.5 h-3.5" />
                            </button>
                        </div>

                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            @click="resetFilters"
                            class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-rose-50 dark:hover:bg-rose-500/15 hover:text-rose-600 dark:hover:text-rose-300 hover:border-rose-200 dark:hover:border-rose-500/30 text-slate-600 dark:text-slate-300 transition-colors cursor-pointer shrink-0"
                            title="Reset semua filter"
                        >
                            <RotateCcw class="w-3.5 h-3.5" />
                            <span>Reset Filter</span>
                        </button>
                    </div>

                    <!-- Right: Global Utility Actions (CSV & Check Expired) -->
                    <div class="grid grid-cols-2 sm:flex sm:items-center gap-2 shrink-0">
                        <button
                            type="button"
                            @click="downloadCsv"
                            class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-100 transition-colors cursor-pointer"
                        >
                            <Download class="w-3.5 h-3.5" />
                            <span>Export CSV</span>
                        </button>

                        <button
                            type="button"
                            :disabled="checkingExpired"
                            @click="runCheckExpired"
                            class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-bold bg-amber-500 hover:bg-amber-400 text-slate-950 shadow-xs disabled:opacity-60 transition-colors cursor-pointer"
                        >
                            <Loader2 v-if="checkingExpired" class="w-3.5 h-3.5 animate-spin" />
                            <Clock v-else class="w-3.5 h-3.5" />
                            <span>Check Expired</span>
                        </button>
                    </div>
                </div>

                <!-- Row 2: Dedicated Batch Print Bar -->
                <div class="px-5 py-2.5 border-b border-slate-100 dark:border-slate-800/70 bg-slate-50/70 dark:bg-[#0f152a]/70 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                    <div class="flex items-center gap-2 text-xs min-w-0">
                        <template v-if="selectedBatch">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 shrink-0" />
                            <span class="text-slate-500 dark:text-slate-400 shrink-0">Siap cetak batch:</span>
                            <span class="px-2 py-0.5 rounded-lg font-mono font-bold text-[11px] bg-[#562FD6]/10 dark:bg-[#562FD6]/25 text-[#4A24B7] dark:text-[#C4B5FD] truncate">
                                {{ selectedBatch }}
                            </span>
                        </template>
                        <template v-else>
                            <Printer class="w-3.5 h-3.5 text-slate-400 shrink-0" />
                            <span class="text-slate-500 dark:text-slate-400">
                                Pilih <strong class="text-slate-700 dark:text-slate-200">Comment / Batch</strong> terlebih dahulu untuk mencetak voucher.
                            </span>
                        </template>
                    </div>

                    <div class="grid grid-cols-2 sm:flex sm:items-center gap-2 shrink-0">
                        <button
                            type="button"
                            @click="openPrintSheet({ template: 'default', qr: true })"
                            :class="[
                                'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer transition-all',
                                selectedBatch
                                    ? 'bg-indigo-600 hover:bg-indigo-500 text-white shadow-sm shadow-indigo-600/25'
                                    : 'border border-indigo-200 dark:border-indigo-500/35 bg-white dark:bg-indigo-500/15 hover:bg-indigo-50 dark:hover:bg-indigo-500/25 text-indigo-700 dark:text-indigo-200',
                            ]"
                            :title="selectedBatch ? 'Cetak batch terpilih (QR ON)' : 'Pilih batch terlebih dahulu'"
                        >
                            <Printer class="w-3.5 h-3.5" />
                            <span>Print</span>
                        </button>

                        <button
                            type="button"
                            @click="openPrintSheet({ template: 'default', qr: true })"
                            :class="[
                                'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer transition-all',
                                selectedBatch
                                    ? 'bg-[#0EA5B7] hover:bg-[#14C3D6] text-white shadow-sm shadow-cyan-600/25'
                                    : 'border border-cyan-200 dark:border-cyan-500/35 bg-white dark:bg-cyan-500/15 hover:bg-cyan-50 dark:hover:bg-cyan-500/25 text-cyan-800 dark:text-cyan-200',
                            ]"
                            :title="selectedBatch ? 'Cetak batch dengan QR' : 'Pilih batch terlebih dahulu'"
                        >
                            <QrCode class="w-3.5 h-3.5" />
                            <span>QR</span>
                        </button>

                        <button
                            type="button"
                            @click="openPrintSheet({ template: 'small', qr: true })"
                            :class="[
                                'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer transition-all',
                                selectedBatch
                                    ? 'bg-violet-600 hover:bg-violet-500 text-white shadow-sm shadow-violet-600/25'
                                    : 'border border-violet-200 dark:border-violet-500/35 bg-white dark:bg-violet-500/15 hover:bg-violet-50 dark:hover:bg-violet-500/25 text-violet-700 dark:text-violet-200',
                            ]"
                            :title="selectedBatch ? 'Cetak template Small (QR ON)' : 'Pilih batch terlebih dahulu'"
                        >
                            <Ticket class="w-3.5 h-3.5" />
                            <span>Small</span>
                        </button>

                        <button
                            type="button"
                            @click="openPrintSheet({ template: 'thermal', qr: true })"
                            :class="[
                                'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer transition-all',
                                selectedBatch
                                    ? 'bg-slate-700 hover:bg-slate-600 text-white shadow-sm'
                                    : 'border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200',
                            ]"
                            :title="selectedBatch ? 'Cetak template Thermal' : 'Pilih batch terlebih dahulu'"
                        >
                            <Receipt class="w-3.5 h-3.5" />
                            <span>Thermal</span>
                        </button>

                        <button
                            type="button"
                            @click="openWhatsAppBatch"
                            :class="[
                                'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer transition-all',
                                selectedBatch
                                    ? 'bg-emerald-600 hover:bg-emerald-500 text-white shadow-sm shadow-emerald-600/25'
                                    : 'border border-emerald-200 dark:border-emerald-500/35 bg-white dark:bg-emerald-500/15 hover:bg-emerald-50 dark:hover:bg-emerald-500/25 text-emerald-700 dark:text-emerald-300',
                            ]"
                            :title="selectedBatch ? 'Bagikan daftar voucher batch ini ke WhatsApp' : 'Pilih batch terlebih dahulu'"
                        >
                            <MessageCircle class="w-3.5 h-3.5" />
                            <span>WhatsApp</span>
                        </button>
                    </div>
                </div>

                <!-- Inline Auto-Dismiss Print Warning -->
                <div
                    v-if="printWarning"
                    class="px-5 py-2.5 bg-amber-50 dark:bg-amber-950/60 border-b border-amber-200 dark:border-amber-800/80 text-xs font-semibold text-amber-800 dark:text-amber-300 flex items-center justify-between gap-2"
                >
                    <span class="flex items-center gap-2">
                        <AlertTriangle class="w-4 h-4 text-amber-500 shrink-0" />
                        {{ printWarning }}
                    </span>
                    <button type="button" @click="printWarning = ''" class="opacity-70 hover:opacity-100 cursor-pointer">
                        <X class="w-3.5 h-3.5" />
                    </button>
                </div>

                <!-- Users Table (Exact Column Order from Screenshot 4) -->
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs whitespace-nowrap">
                        <thead class="bg-slate-50 dark:bg-[#0e1528] text-slate-500 dark:text-slate-400 uppercase tracking-wider text-[11px]">
                            <tr>
                                <th class="px-4 py-3 font-semibold text-center w-24">Action</th>
                                <th class="px-3 py-3 font-semibold w-12">No</th>
                                <th class="px-4 py-3 font-semibold">Username</th>
                                <th class="px-4 py-3 font-semibold text-center w-24">Print</th>
                                <th class="px-4 py-3 font-semibold">Password</th>
                                <th class="px-4 py-3 font-semibold">Profile</th>
                                <th class="px-4 py-3 font-semibold">Status / Expire</th>
                                <th class="px-4 py-3 font-semibold">Comment</th>
                            </tr>
                        </thead>

                        <tbody v-if="paginatedUsers.length > 0" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <tr
                                v-for="(u, idx) in paginatedUsers"
                                :key="u.id || u.username"
                                class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40 transition-colors"
                            >
                                <td class="px-4 py-2.5 text-center">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button
                                            type="button"
                                            @click="openEditUserModal(u)"
                                            class="p-1 rounded-lg text-indigo-500 hover:bg-indigo-500/15 cursor-pointer"
                                            title="Edit user"
                                        >
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="deleteUser(u)"
                                            class="p-1 rounded-lg text-rose-500 hover:bg-rose-500/15 cursor-pointer"
                                            title="Hapus user"
                                        >
                                            <Trash2 class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>

                                <td class="px-3 py-2.5 text-slate-500 dark:text-slate-400">
                                    {{ (currentPage - 1) * perPage + idx + 1 }}
                                </td>

                                <td class="px-4 py-2.5 font-mono font-bold text-slate-900 dark:text-white">
                                    {{ u.username }}
                                </td>

                                <td class="px-4 py-2.5 text-center">
                                    <div v-if="!u.is_used" class="inline-flex items-center gap-2">
                                        <button
                                            type="button"
                                            @click="openPrintSheet({ template: 'default', qr: true, user: u })"
                                            class="p-1 rounded-lg text-indigo-500 hover:bg-indigo-500/15 cursor-pointer"
                                            title="Print voucher (QR ON)"
                                        >
                                            <Printer class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="openQuickQr(u)"
                                            class="p-1 rounded-lg text-indigo-400 hover:bg-indigo-500/15 cursor-pointer"
                                            title="Quick QR Code"
                                        >
                                            <QrCode class="w-3.5 h-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="openWhatsAppSingle(u)"
                                            class="p-1 rounded-lg text-emerald-600 dark:text-emerald-400 hover:bg-emerald-500/15 cursor-pointer"
                                            title="Bagikan voucher ke WhatsApp"
                                        >
                                            <MessageCircle class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                    <span
                                        v-else
                                        class="text-[11px] text-slate-400 dark:text-slate-500 select-none"
                                        title="Voucher sudah terpakai, tidak dapat dicetak"
                                    >
                                        Terpakai
                                    </span>
                                </td>

                                <td class="px-4 py-2.5 font-mono text-slate-600 dark:text-slate-300">
                                    {{ u.password }}
                                </td>

                                <td class="px-4 py-2.5">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-indigo-500/20 text-indigo-600 dark:text-indigo-300">
                                        {{ u.profile || '-' }}
                                    </span>
                                </td>

                                <td class="px-4 py-2.5">
                                    <div v-if="u.status_type === 'online'" class="inline-flex items-center gap-1.5">
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                            Online
                                        </span>
                                        <span
                                            v-if="u.expires_label"
                                            class="font-mono text-[11px] text-amber-600 dark:text-amber-300"
                                        >
                                            {{ u.expires_label }}
                                        </span>
                                    </div>
                                    <span
                                        v-else-if="u.status_type === 'expired'"
                                        class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold bg-rose-500/15 text-rose-600 dark:text-rose-400"
                                    >
                                        Expired
                                    </span>
                                    <span
                                        v-else-if="u.status_type === 'exp'"
                                        class="font-mono text-amber-600 dark:text-amber-300"
                                    >
                                        {{ u.status_label }}
                                    </span>
                                    <span
                                        v-else-if="u.status_type === 'used'"
                                        class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold bg-cyan-500/15 text-cyan-700 dark:text-cyan-300"
                                    >
                                        Terpakai
                                    </span>
                                    <span v-else class="text-slate-500 dark:text-slate-400">
                                        Unused
                                    </span>
                                </td>

                                <td class="px-4 py-2.5 text-slate-500 dark:text-slate-400">
                                    {{ u.comment || '-' }}
                                </td>
                            </tr>
                        </tbody>

                        <tbody v-else>
                            <tr>
                                <td colspan="8" class="px-6 py-12 text-center text-slate-400 dark:text-slate-500">
                                    Belum ada user RADIUS. Klik <strong>+ Add User</strong> atau <strong>Generate Vouchers</strong>.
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

        <!-- Add / Edit Single User Modal -->
        <AppModal
            :show="showAddUserModal"
            max-width="md"
            :title="editingUser ? 'Edit RADIUS User' : 'Tambah RADIUS User'"
            :subtitle="editingUser ? `Perbarui kredensial & profile untuk ${editingUser.username}` : 'Buat satu akun Hotspot / voucher manual'"
            icon-bg="bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]"
            @close="showAddUserModal = false"
        >
            <template #icon>
                <Edit3 v-if="editingUser" class="w-5 h-5" />
                <UserPlus v-else class="w-5 h-5" />
            </template>

            <form id="add-radius-user-form" class="space-y-4" @submit.prevent="submitAddUser">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Username <span class="text-rose-500">*</span>
                    </label>
                    <input
                        v-model="addUserForm.username"
                        type="text"
                        required
                        placeholder="Contoh: user123"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                    <p v-if="addUserForm.errors.username" class="text-xs text-rose-500 mt-1">{{ addUserForm.errors.username }}</p>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Password <span class="text-rose-500">*</span>
                    </label>
                    <input
                        v-model="addUserForm.password"
                        type="text"
                        required
                        placeholder="Sama dengan username untuk mode voucher"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                    <p v-if="addUserForm.errors.password" class="text-xs text-rose-500 mt-1">{{ addUserForm.errors.password }}</p>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">RADIUS Profile</label>
                    <AppSelect
                        v-model="addUserForm.profile"
                        :options="addUserProfileOptions"
                        searchable
                        search-placeholder="Cari profile..."
                        placeholder="Tanpa Profile"
                    />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Comment <span class="font-normal text-slate-400">(Opsional)</span>
                    </label>
                    <input
                        v-model="addUserForm.comment"
                        type="text"
                        placeholder="Catatan opsional"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                </div>
            </form>

            <template #footer>
                <div class="grid grid-cols-2 sm:flex sm:items-center sm:justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showAddUserModal = false"
                        class="px-4 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 transition-colors cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="add-radius-user-form"
                        :disabled="addUserForm.processing"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-md shadow-[#562FD6]/25 disabled:opacity-60 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="addUserForm.processing" class="w-4 h-4 animate-spin" />
                        <Save v-else class="w-4 h-4" />
                        <span>{{ editingUser ? 'Simpan Perubahan' : 'Simpan User' }}</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Generate Batch Vouchers Modal -->
        <AppModal
            :show="showGenerateModal"
            max-width="xl"
            title="Generate RADIUS Vouchers"
            subtitle="Buat banyak kode voucher Hotspot secara massal sekaligus"
            icon-bg="bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
            @close="showGenerateModal = false"
        >
            <template #icon>
                <Wand2 class="w-5 h-5" />
            </template>

            <form id="generate-vouchers-form" class="space-y-4" @submit.prevent="submitGenerate">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Qty (1–500)</label>
                        <input
                            v-model.number="genForm.qty"
                            type="number"
                            min="1"
                            max="500"
                            required
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">User Mode</label>
                        <AppSelect v-model="genForm.user_mode" :options="genUserModeOptions" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Code Length (4–12)</label>
                        <input
                            v-model.number="genForm.length"
                            type="number"
                            min="4"
                            max="12"
                            required
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Character Set</label>
                        <AppSelect v-model="genForm.charset" :options="genCharsetOptions" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Prefix <span class="font-normal text-slate-400">(Opsional)</span>
                        </label>
                        <input
                            v-model="genForm.prefix"
                            type="text"
                            placeholder="Contoh: HN"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">RADIUS Profile</label>
                        <AppSelect
                            v-model="genForm.service_package_id"
                            :options="genProfileOptions"
                            placeholder="Pilih Profile"
                        />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                            Comment / Batch Label <span class="font-normal text-slate-400">(Opsional)</span>
                        </label>
                        <input
                            v-model="genForm.comment"
                            type="text"
                            placeholder="Contoh: Reseller-A"
                            class="w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                        />
                    </div>
                </div>
            </form>

            <template #footer>
                <div class="grid grid-cols-2 sm:flex sm:items-center sm:justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showGenerateModal = false"
                        class="px-4 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 transition-colors cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="generate-vouchers-form"
                        :disabled="genForm.processing"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-emerald-600 to-emerald-500 hover:from-emerald-500 hover:to-emerald-400 text-white shadow-md shadow-emerald-600/25 disabled:opacity-60 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="genForm.processing" class="w-4 h-4 animate-spin" />
                        <span>Generate {{ genForm.qty }} Vouchers</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Quick QR Modal -->
        <AppModal
            :show="Boolean(qrModalUser)"
            max-width="xs"
            title="QR Code Login"
            :subtitle="qrModalUser ? `Profile: ${qrModalUser.profile}` : ''"
            icon-bg="bg-[#14C3D6]/15 text-[#0EA5B7] dark:text-[#14C3D6]"
            @close="qrModalUser = null"
        >
            <template #icon>
                <QrCode class="w-5 h-5" />
            </template>

            <div v-if="qrModalUser" class="text-center py-2">
                <div class="p-3.5 rounded-2xl bg-white inline-block border border-slate-200 shadow-xs">
                    <img v-if="qrModalImg" :src="qrModalImg" alt="QR Code" class="w-52 h-52" />
                </div>
                <div class="mt-3.5 font-mono font-bold text-base text-[#1B1642] dark:text-white">{{ qrModalUser.username }}</div>
                <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                    Scan kamera HP untuk login otomatis
                </div>
                <div class="mt-4">
                    <button
                        type="button"
                        @click="const u = qrModalUser; qrModalUser = null; openWhatsAppSingle(u)"
                        class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold bg-emerald-600 hover:bg-emerald-500 text-white shadow-sm shadow-emerald-600/25 transition-colors cursor-pointer"
                    >
                        <MessageCircle class="w-3.5 h-3.5" />
                        <span>Bagikan ke WhatsApp</span>
                    </button>
                </div>
            </div>
        </AppModal>

        <!-- Import User Hotspot dari MikroTik Modal -->
        <AppModal
            :show="showImportModal"
            max-width="2xl"
            title="Import User Hotspot dari MikroTik"
            subtitle="Tarik daftar user lokal /ip/hotspot/user dari MikroTik ke RadiusOps & FreeRADIUS"
            icon-bg="bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA]"
            @close="showImportModal = false"
        >
            <template #icon>
                <DownloadCloud class="w-5 h-5" />
            </template>

            <div class="space-y-4">
                <!-- Step 1: Pilih Router & Tarik Daftar -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3">
                    <div class="flex items-center gap-2">
                        <span class="w-5 h-5 rounded-md bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA] text-[11px] font-extrabold flex items-center justify-center">1</span>
                        <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Pilih Router MikroTik Sumber</span>
                    </div>

                    <div class="flex flex-col sm:flex-row gap-2.5">
                        <div class="flex-1 min-w-0">
                            <AppSelect
                                v-model="importRouterId"
                                :options="importRouterOptions"
                                placeholder="Pilih router MikroTik..."
                            />
                        </div>
                        <button
                            type="button"
                            :disabled="importLoading || !importRouterId"
                            @click="fetchMikrotikHotspotUsers"
                            class="h-10 px-4 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center justify-center gap-2 shadow-sm shadow-[#562FD6]/25 disabled:opacity-50 cursor-pointer shrink-0"
                        >
                            <Loader2 v-if="importLoading" class="w-4 h-4 animate-spin" />
                            <Server v-else class="w-4 h-4" />
                            <span>{{ importLoading ? 'Mengambil...' : 'Ambil User MikroTik' }}</span>
                        </button>
                    </div>

                    <p v-if="importError" class="text-xs text-rose-600 dark:text-rose-400 font-medium">
                        {{ importError }}
                    </p>
                </div>

                <!-- Step 2: Pilih per Comment / User -->
                <div v-if="importLoadedRouter" class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 text-[11px] font-extrabold flex items-center justify-center">2</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">
                                Pilih User per Comment ({{ importSelectedNames.length }} dipilih / {{ filteredImportUsers.length }} tampil)
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-3 text-[11px] text-slate-600 dark:text-slate-300">
                            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                                <input v-model="importHideExisting" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                                <span>Sembunyikan duplikat</span>
                            </label>
                            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                                <input v-model="importHideUsed" type="checkbox" class="rounded border-slate-300 text-[#562FD6]" />
                                <span>Belum terpakai saja</span>
                            </label>
                            <button
                                v-if="importSelectedNames.length > 0"
                                type="button"
                                @click="clearAllImportSelection"
                                class="text-rose-600 dark:text-rose-400 font-bold hover:underline cursor-pointer"
                            >
                                Kosongkan ({{ importSelectedNames.length }})
                            </button>
                        </div>
                    </div>

                    <!-- Pilih Cepat per Comment (Multi-select Chips) -->
                    <div
                        v-if="importCommentGroups.length > 0"
                        class="rounded-xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#11172a] p-3 space-y-2"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-[11px] font-bold text-slate-600 dark:text-slate-300">
                                Pilih Cepat per Comment ({{ importCommentGroups.length }} grup — klik untuk memilih):
                            </span>
                            <input
                                v-if="importCommentGroups.length > 6"
                                v-model="importCommentSearch"
                                type="text"
                                placeholder="Filter comment..."
                                class="h-7 w-44 px-2.5 rounded-lg text-[11px] border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#0d1224] text-slate-800 dark:text-slate-100"
                            />
                        </div>
                        <div class="flex flex-wrap gap-1.5 max-h-28 overflow-y-auto pr-1">
                            <button
                                v-for="grp in visibleImportCommentGroups"
                                :key="grp.key"
                                type="button"
                                @click="toggleImportCommentGroup(grp)"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl text-[11px] font-semibold border transition-all cursor-pointer max-w-full',
                                    grp.allSelected
                                        ? 'bg-[#562FD6] border-[#562FD6] text-white shadow-sm shadow-[#562FD6]/25'
                                        : grp.partial
                                            ? 'bg-[#562FD6]/10 border-[#562FD6]/50 text-[#562FD6] dark:text-[#A78BFA]'
                                            : 'bg-slate-50 dark:bg-[#0d1224] border-slate-200 dark:border-slate-700/80 text-slate-700 dark:text-slate-200 hover:border-[#562FD6]/50 hover:bg-[#562FD6]/5',
                                ]"
                                :title="`Klik untuk ${grp.allSelected ? 'membatalkan' : 'memilih'} semua ${grp.count} user pada comment: ${grp.label}`"
                            >
                                <span
                                    :class="[
                                        'w-3.5 h-3.5 rounded flex items-center justify-center shrink-0 border text-[10px]',
                                        grp.allSelected
                                            ? 'bg-white/20 border-white/40 text-white'
                                            : grp.partial
                                                ? 'bg-[#562FD6]/20 border-[#562FD6] text-[#562FD6] dark:text-[#A78BFA]'
                                                : 'border-slate-300 dark:border-slate-600',
                                    ]"
                                >
                                    <Check v-if="grp.allSelected" class="w-2.5 h-2.5" />
                                    <span v-else-if="grp.partial" class="w-1.5 h-0.5 bg-current rounded" />
                                </span>
                                <span class="truncate max-w-[180px]">{{ grp.label }}</span>
                                <span
                                    :class="[
                                        'px-1.5 py-0.2 rounded-md text-[10px] font-bold shrink-0',
                                        grp.allSelected
                                            ? 'bg-white/20 text-white'
                                            : 'bg-slate-200/80 dark:bg-slate-800 text-slate-600 dark:text-slate-300',
                                    ]"
                                >
                                    {{ grp.partial ? `${grp.selectedCount}/${grp.count}` : grp.count }}
                                </span>
                            </button>
                            <span
                                v-if="visibleImportCommentGroups.length === 0"
                                class="text-[11px] text-slate-400 py-1"
                            >
                                Tidak ada comment yang cocok.
                            </span>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <input
                            v-model="importSearch"
                            type="text"
                            placeholder="Cari username / comment..."
                            class="h-9 px-3 rounded-xl text-xs border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#141b31] text-slate-900 dark:text-white"
                        />
                        <AppSelect v-model="importFilterProfile" :options="importMtProfileOptions" searchable search-placeholder="Cari profile MT..." size="sm" />
                        <AppSelect v-model="importFilterComment" :options="importMtCommentOptions" searchable search-placeholder="Cari comment MT..." size="sm" />
                    </div>

                    <div class="rounded-xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#11172a] overflow-hidden">
                        <div class="max-h-52 overflow-y-auto">
                            <table class="w-full text-left text-xs">
                                <thead class="sticky top-0 bg-slate-100 dark:bg-[#0d1224] text-[10px] font-bold uppercase tracking-wider text-slate-500">
                                    <tr>
                                        <th class="px-3 py-2 w-8">
                                            <input
                                                type="checkbox"
                                                :checked="allFilteredImportSelected"
                                                @change="toggleSelectAllImport"
                                                title="Pilih / batal pilih semua user yang tampil pada filter saat ini"
                                                class="rounded border-slate-300 text-[#562FD6] cursor-pointer"
                                            />
                                        </th>
                                        <th class="px-2.5 py-2">Username</th>
                                        <th class="px-2.5 py-2">Password</th>
                                        <th class="px-2.5 py-2">Profile MT</th>
                                        <th class="px-2.5 py-2">Comment</th>
                                        <th class="px-2.5 py-2 text-right">Info</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                                    <tr v-if="filteredImportUsers.length === 0">
                                        <td colspan="6" class="px-4 py-6 text-center text-slate-400">
                                            Tidak ada user MikroTik yang cocok dengan filter.
                                        </td>
                                    </tr>
                                    <tr
                                        v-for="u in visibleImportUsers"
                                        :key="u.id || u.username"
                                        @click="toggleImportUser(u.username)"
                                        class="hover:bg-slate-50 dark:hover:bg-slate-800/40 cursor-pointer"
                                    >
                                        <td class="px-3 py-2">
                                            <input
                                                type="checkbox"
                                                :checked="importSelectedSet.has(u.username)"
                                                @click.stop
                                                @change="toggleImportUser(u.username)"
                                                class="rounded border-slate-300 text-[#562FD6] cursor-pointer"
                                            />
                                        </td>
                                        <td class="px-2.5 py-2 font-mono font-bold text-[#1B1642] dark:text-white">{{ u.username }}</td>
                                        <td class="px-2.5 py-2 font-mono text-slate-500 dark:text-slate-400">{{ u.password || u.username }}</td>
                                        <td class="px-2.5 py-2 text-slate-600 dark:text-slate-300">{{ u.profile }}</td>
                                        <td class="px-2.5 py-2 text-slate-400 truncate max-w-[140px]">{{ u.comment || '-' }}</td>
                                        <td class="px-2.5 py-2 text-right whitespace-nowrap">
                                            <span
                                                v-if="u.already_exists"
                                                class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-500/15 text-amber-600 dark:text-amber-300"
                                            >
                                                Sudah Ada
                                            </span>
                                            <span
                                                v-else-if="u.is_used"
                                                class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-slate-200 dark:bg-slate-700 text-slate-600 dark:text-slate-300"
                                            >
                                                Terpakai
                                            </span>
                                            <span
                                                v-else
                                                class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-emerald-500/15 text-emerald-600 dark:text-emerald-300"
                                            >
                                                Baru
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div
                            v-if="filteredImportUsers.length > visibleImportUsers.length"
                            class="px-3 py-2 border-t border-slate-100 dark:border-slate-800 bg-slate-50/80 dark:bg-[#0d1224] flex items-center justify-between gap-2 text-[11px] text-slate-500"
                        >
                            <span>
                                Menampilkan {{ visibleImportUsers.length }} dari {{ filteredImportUsers.length }} user (centang Pilih Semua tetap memilih seluruh {{ filteredImportUsers.length }} user)
                            </span>
                            <button
                                type="button"
                                @click="importVisibleLimit += 300"
                                class="text-[#562FD6] dark:text-[#A78BFA] font-bold hover:underline cursor-pointer shrink-0"
                            >
                                Tampilkan +300 lagi
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Step 3: Pemetaan Profile MikroTik -> Profile RADIUS & Opsi -->
                <div v-if="importLoadedRouter && importMtUsers.length > 0" class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-[11px] font-extrabold flex items-center justify-center">3</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">Pilih Profile Baru di RADIUS &amp; Opsi Migrasi</span>
                        </div>
                        <span class="text-[11px] text-slate-400">Tanpa batas jumlah user</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Terapkan 1 Profile RADIUS ke Semua
                            </label>
                            <AppSelect
                                v-model="importTargetPackageId"
                                :options="importTargetPackageOptions"
                                placeholder="Pilih profile Hotspot RADIUS..."
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Label Batch / Comment Default <span class="text-slate-400 font-normal">(opsional)</span>
                            </label>
                            <input
                                v-model="importBatchLabel"
                                type="text"
                                placeholder="Otomatis: Import-Router"
                                class="w-full h-10 px-3.5 rounded-xl text-xs border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#141b31] text-slate-900 dark:text-white"
                            />
                        </div>
                    </div>

                    <!-- Per-MikroTik-Profile Mapping (when users come from different MikroTik profiles) -->
                    <div
                        v-if="selectedMtProfileGroups.length > 0"
                        class="rounded-xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#11172a] p-3 space-y-2"
                    >
                        <p class="text-[11px] font-bold text-slate-600 dark:text-slate-300">
                            Pemetaan Profile MikroTik → Profile RADIUS ({{ selectedMtProfileGroups.length }} profile ditemukan):
                        </p>
                        <div class="space-y-2 max-h-44 overflow-y-auto pr-1">
                            <div
                                v-for="grp in selectedMtProfileGroups"
                                :key="grp.mtProfile"
                                class="grid grid-cols-1 sm:grid-cols-12 items-center gap-2"
                            >
                                <div class="sm:col-span-5 flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-slate-50 dark:bg-[#0d1224] border border-slate-200/70 dark:border-slate-800">
                                    <span class="font-mono text-xs font-bold text-slate-700 dark:text-slate-200 truncate" :title="grp.mtProfile">
                                        {{ grp.mtProfile }}
                                    </span>
                                    <span class="px-1.5 py-0.5 rounded-md text-[10px] font-bold bg-[#562FD6]/10 text-[#562FD6] dark:text-[#A78BFA] shrink-0">
                                        {{ grp.count }} user
                                    </span>
                                </div>
                                <div class="sm:col-span-7">
                                    <AppSelect
                                        v-model="importProfileMap[grp.mtProfile]"
                                        :options="importTargetPackageOptions"
                                        size="sm"
                                        placeholder="Pilih Profile RADIUS..."
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                    <div
                        v-else
                        class="rounded-xl border border-dashed border-slate-200 dark:border-slate-700/80 bg-white/60 dark:bg-[#11172a]/50 px-3.5 py-2.5 text-[11px] text-slate-500 dark:text-slate-400"
                    >
                        Pilih minimal 1 <strong>Comment</strong> atau user di Langkah 2 terlebih dahulu untuk melihat daftar pemetaan profile MikroTik → RADIUS.
                    </div>

                    <div class="space-y-2 pt-1">
                        <label class="flex items-center gap-2 text-xs text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                            <input v-model="importSkipExisting" type="checkbox" class="w-4 h-4 rounded border-slate-300 text-[#562FD6]" />
                            <span>Lewati username yang sudah ada di RadiusOps (aman, tidak menimpa data lama)</span>
                        </label>
                        <label class="flex items-center gap-2 text-xs text-amber-700 dark:text-amber-300 cursor-pointer select-none">
                            <input v-model="importRemoveFromMikrotik" type="checkbox" class="w-4 h-4 rounded border-amber-400 text-amber-600" />
                            <span>Hapus user lokal di MikroTik setelah berhasil diimpor (migrasi penuh ke FreeRADIUS)</span>
                        </label>
                    </div>
                </div>
            </div>

            <template #footer>
                <div class="flex items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showImportModal = false"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        :disabled="importSubmitting || importSelectedNames.length === 0"
                        @click="submitImportFromMikrotik"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-50 cursor-pointer"
                    >
                        <Loader2 v-if="importSubmitting" class="w-4 h-4 animate-spin" />
                        <DownloadCloud v-else class="w-4 h-4" />
                        <span>Import {{ importSelectedNames.length }} User ke RADIUS</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Ubah Profile Masal Modal (by Comment atau Profile) -->
        <AppModal
            :show="showBulkProfileModal"
            max-width="xl"
            title="Ubah Profile Masal"
            subtitle="Pindahkan banyak user Hotspot sekaligus ke Profile RADIUS baru berdasarkan Comment atau Profile lama"
            icon-bg="bg-cyan-500/15 text-cyan-600 dark:text-cyan-400"
            @close="showBulkProfileModal = false"
        >
            <template #icon>
                <ArrowRightLeft class="w-5 h-5" />
            </template>

            <div class="space-y-4">
                <!-- Mode Switcher -->
                <div class="grid grid-cols-2 gap-2 p-1 rounded-2xl bg-slate-100 dark:bg-[#0d1224] border border-slate-200/80 dark:border-slate-800">
                    <button
                        type="button"
                        @click="bulkProfileMode = 'comment'; bulkSourceSearch = ''"
                        :class="[
                            'h-9 rounded-xl text-xs font-bold transition-all cursor-pointer',
                            bulkProfileMode === 'comment'
                                ? 'bg-white dark:bg-[#1a2238] text-[#562FD6] dark:text-[#A78BFA] shadow-sm'
                                : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white',
                        ]"
                    >
                        Berdasarkan Comment ({{ bulkCommentGroups.length }})
                    </button>
                    <button
                        type="button"
                        @click="bulkProfileMode = 'profile'; bulkSourceSearch = ''"
                        :class="[
                            'h-9 rounded-xl text-xs font-bold transition-all cursor-pointer',
                            bulkProfileMode === 'profile'
                                ? 'bg-white dark:bg-[#1a2238] text-[#562FD6] dark:text-[#A78BFA] shadow-sm'
                                : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white',
                        ]"
                    >
                        Berdasarkan Profile Lama ({{ bulkProfileGroups.length }})
                    </button>
                </div>

                <!-- Step 1: Pilih Sumber (Comment atau Profile) -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 text-[11px] font-extrabold flex items-center justify-center">1</span>
                            <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">
                                {{ bulkProfileMode === 'comment' ? 'Pilih Comment Sumber' : 'Pilih Profile Lama Sumber' }}
                            </span>
                        </div>
                        <div class="flex items-center gap-2.5 text-[11px]">
                            <button
                                v-if="visibleBulkGroups.length > 0"
                                type="button"
                                @click="selectAllVisibleBulkGroups"
                                class="text-[#562FD6] dark:text-[#A78BFA] font-bold hover:underline cursor-pointer"
                            >
                                Pilih Semua
                            </button>
                            <button
                                v-if="activeBulkSelectedKeys.length > 0"
                                type="button"
                                @click="clearBulkSelection"
                                class="text-rose-600 dark:text-rose-400 font-bold hover:underline cursor-pointer"
                            >
                                Kosongkan ({{ activeBulkSelectedKeys.length }})
                            </button>
                        </div>
                    </div>

                    <input
                        v-if="activeBulkGroups.length > 6"
                        v-model="bulkSourceSearch"
                        type="text"
                        :placeholder="bulkProfileMode === 'comment' ? 'Cari comment...' : 'Cari nama profile...'"
                        class="w-full h-9 px-3 rounded-xl text-xs border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#141b31] text-slate-900 dark:text-white"
                    />

                    <div class="rounded-xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#11172a] p-3">
                        <div v-if="visibleBulkGroups.length > 0" class="flex flex-wrap gap-1.5 max-h-40 overflow-y-auto pr-1">
                            <button
                                v-for="grp in visibleBulkGroups"
                                :key="grp.key"
                                type="button"
                                @click="toggleBulkSourceKey(grp.key)"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl text-xs font-semibold border transition-all cursor-pointer max-w-full',
                                    activeBulkSelectedKeys.includes(grp.key)
                                        ? 'bg-[#562FD6] border-[#562FD6] text-white shadow-sm shadow-[#562FD6]/25'
                                        : 'bg-slate-50 dark:bg-[#0d1224] border-slate-200 dark:border-slate-700/80 text-slate-700 dark:text-slate-200 hover:border-[#562FD6]/50 hover:bg-[#562FD6]/5',
                                ]"
                            >
                                <span
                                    :class="[
                                        'w-3.5 h-3.5 rounded flex items-center justify-center shrink-0 border',
                                        activeBulkSelectedKeys.includes(grp.key)
                                            ? 'bg-white/20 border-white/40 text-white'
                                            : 'border-slate-300 dark:border-slate-600',
                                    ]"
                                >
                                    <Check v-if="activeBulkSelectedKeys.includes(grp.key)" class="w-2.5 h-2.5" />
                                </span>
                                <span class="truncate max-w-[200px]">{{ grp.label }}</span>
                                <span
                                    :class="[
                                        'px-1.5 py-0.5 rounded-md text-[10px] font-bold shrink-0',
                                        activeBulkSelectedKeys.includes(grp.key)
                                            ? 'bg-white/20 text-white'
                                            : 'bg-slate-200/80 dark:bg-slate-800 text-slate-600 dark:text-slate-300',
                                    ]"
                                >
                                    {{ grp.count }} user
                                </span>
                            </button>
                        </div>
                        <p v-else class="text-xs text-slate-400 text-center py-3">
                            Tidak ada {{ bulkProfileMode === 'comment' ? 'comment' : 'profile' }} yang cocok.
                        </p>
                    </div>

                    <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer select-none">
                        <input v-model="bulkOnlyUnused" type="checkbox" class="w-4 h-4 rounded border-slate-300 text-[#562FD6]" />
                        <span>Hanya ubah voucher yang belum terpakai (Unused)</span>
                    </label>
                </div>

                <!-- Step 2: Pilih Profile RADIUS Baru -->
                <div class="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0d1224]/60 p-4 space-y-3">
                    <div class="flex items-center gap-2">
                        <span class="w-5 h-5 rounded-md bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-[11px] font-extrabold flex items-center justify-center">2</span>
                        <span class="text-[11px] font-extrabold uppercase tracking-wider text-[#1B1642] dark:text-white">
                            Pilih Profile RADIUS Tujuan
                        </span>
                    </div>

                    <AppSelect
                        v-model="bulkTargetPackageId"
                        :options="importTargetPackageOptions"
                        searchable
                        search-placeholder="Cari profile RADIUS..."
                        placeholder="Pilih profile Hotspot baru..."
                    />

                    <div
                        v-if="bulkSelectedTargetPackage"
                        class="rounded-xl border border-emerald-200/80 dark:border-emerald-500/30 bg-emerald-50/70 dark:bg-emerald-500/10 px-3.5 py-2.5 text-xs text-emerald-800 dark:text-emerald-200 space-y-1"
                    >
                        <div class="font-bold">
                            Ringkasan: {{ bulkAffectedCount }} user → {{ bulkSelectedTargetPackage.name }}
                        </div>
                        <div class="text-[11px] opacity-85">
                            Validity: <strong>{{ bulkSelectedTargetPackage.validity || 'Unlimited' }}</strong>
                            · Rate Limit: <strong>{{ bulkSelectedTargetPackage.rate_limit || 'Unlimited' }}</strong>
                            · Harga: <strong>{{ props.branding.currency }} {{ Number(bulkSelectedTargetPackage.selling_price ?? bulkSelectedTargetPackage.price ?? 0).toLocaleString('id-ID') }}</strong>
                        </div>
                        <div class="text-[11px] opacity-80">
                            Otomatis menyinkronkan <code>radusergroup</code> &amp; <code>Mikrotik-Rate-Limit</code> ke FreeRADIUS.
                        </div>
                    </div>
                </div>
            </div>

            <template #footer>
                <div class="flex items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showBulkProfileModal = false"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        :disabled="bulkSubmitting || bulkAffectedCount === 0 || !bulkTargetPackageId"
                        @click="submitBulkProfileUpdate"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-[#562FD6]/25 disabled:opacity-50 cursor-pointer"
                    >
                        <Loader2 v-if="bulkSubmitting" class="w-4 h-4 animate-spin" />
                        <ArrowRightLeft v-else class="w-4 h-4" />
                        <span>Ubah Profile ({{ bulkAffectedCount }} User)</span>
                    </button>
                </div>
            </template>
        </AppModal>

        <!-- Bagikan ke WhatsApp Modal (Single Voucher & Batch) -->
        <AppModal
            :show="showWaModal"
            max-width="lg"
            :title="waShareMode === 'batch' ? 'Bagikan Batch Voucher ke WhatsApp' : 'Bagikan Voucher ke WhatsApp'"
            :subtitle="waShareMode === 'batch' ? `${waTargetUsers.length} voucher siap dikirim ke pelanggan / reseller` : (waTargetUsers[0] ? `Voucher: ${waTargetUsers[0].username} (${waTargetUsers[0].profile})` : '')"
            icon-bg="bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
            @close="showWaModal = false"
        >
            <template #icon>
                <MessageCircle class="w-5 h-5" />
            </template>

            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Nomor WhatsApp Tujuan <span class="text-slate-400 font-normal">(opsional — kosongkan untuk pilih kontak di WA)</span>
                    </label>
                    <input
                        v-model="waPhone"
                        type="tel"
                        placeholder="Contoh: 081234567890 atau 6281234567890"
                        class="w-full h-10 px-3.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20"
                    />
                    <p v-if="waPhone.trim()" class="text-[11px] text-emerald-600 dark:text-emerald-400 mt-1 font-mono">
                        Format tujuan: +{{ normalizeWaPhone(waPhone) }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-4 text-xs text-slate-600 dark:text-slate-300">
                    <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                        <input v-model="waIncludeLink" type="checkbox" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500/30" />
                        <span>Sertakan link login otomatis</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                        <input v-model="waIncludePrice" type="checkbox" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500/30" />
                        <span>Sertakan harga</span>
                    </label>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Preview Pesan <span class="text-slate-400 font-normal">(dapat diedit sebelum dikirim)</span>
                    </label>
                    <textarea
                        v-model="waMessage"
                        rows="9"
                        class="w-full p-3.5 rounded-2xl text-xs font-mono leading-relaxed border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#0e1427] text-slate-900 dark:text-slate-100 focus:outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20"
                    />
                </div>
            </div>

            <template #footer>
                <div class="flex flex-wrap items-center justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showWaModal = false"
                        class="h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        Tutup
                    </button>
                    <button
                        type="button"
                        @click="copyWaMessage"
                        class="h-10 px-4 rounded-xl border border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 hover:bg-emerald-100 dark:hover:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer"
                    >
                        <Check v-if="waCopied" class="w-4 h-4" />
                        <Copy v-else class="w-4 h-4" />
                        <span>{{ waCopied ? 'Tersalin!' : 'Salin Pesan' }}</span>
                    </button>
                    <button
                        type="button"
                        :disabled="!waMessage.trim()"
                        @click="openWhatsAppLink"
                        class="h-10 px-5 rounded-xl bg-gradient-to-r from-emerald-600 to-green-600 hover:from-emerald-500 hover:to-green-500 text-white text-xs font-bold inline-flex items-center gap-2 shadow-md shadow-emerald-600/25 disabled:opacity-50 cursor-pointer"
                    >
                        <Send class="w-4 h-4" />
                        <span>Kirim via WhatsApp</span>
                    </button>
                </div>
            </template>
        </AppModal>
    </AppLayout>
</template>
