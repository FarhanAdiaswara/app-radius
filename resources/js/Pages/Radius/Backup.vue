<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Archive,
    CheckCircle2,
    Database,
    Download,
    FileArchive,
    HardDriveDownload,
    HardDriveUpload,
    Image,
    Layers,
    Loader2,
    Radio,
    RefreshCw,
    Server,
    ShieldCheck,
    Upload,
    Users,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useToast } from '../../Composables/useToast';
import { getCsrfHeaders, getMetaCsrfToken } from '../../Utils/csrf';

const props = defineProps({
    panel: { type: Object, required: true },
    radius: { type: Object, required: true },
    radiusConnected: { type: Boolean, default: false },
    radiusError: { type: String, default: null },
    defaultRadiusServerIp: { type: String, default: '' },
});

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const page = usePage();
const csrfToken = computed(() => page.props?.csrf_token || getMetaCsrfToken());

// Backup download options (submitted via standard POST form so browser downloads the .json.gz binary)
const includeRadacct = ref(true);
const includeUsers = ref(false);
const downloading = ref(false);
const downloadFormRef = ref(null);

const triggerDownload = () => {
    downloading.value = true;
    downloadFormRef.value?.submit();
    setTimeout(() => {
        downloading.value = false;
    }, 1800);
};

// Restore state
const fileInputRef = ref(null);
const selectedFile = ref(null);
const inspecting = ref(false);
const inspectError = ref('');
const backupManifest = ref(null);
const isDragging = ref(false);

const restoreForm = useForm({
    backup_file: null,
    restore_radius: true,
    restore_radacct: true,
    restore_users: false,
    new_radius_server_ip: '',
    push_mikrotik: false,
});

const handleFileSelected = async (file) => {
    inspectError.value = '';
    backupManifest.value = null;

    if (!file) {
        selectedFile.value = null;
        restoreForm.backup_file = null;
        return;
    }

    selectedFile.value = file;
    restoreForm.backup_file = file;
    inspecting.value = true;

    try {
        const fd = new FormData();
        fd.append('backup_file', file);
        const res = await fetch('/radius/backup/inspect', {
            method: 'POST',
            headers: {
                ...getCsrfHeaders(),
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: fd,
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            inspectError.value = data.message || 'File backup tidak valid.';
            backupManifest.value = null;
        } else {
            backupManifest.value = data.manifest;
        }
    } catch {
        inspectError.value = 'Gagal membaca file backup.';
    } finally {
        inspecting.value = false;
    }
};

const onFileInputChange = (e) => {
    const file = e.target.files?.[0] || null;
    handleFileSelected(file);
};

const onDrop = (e) => {
    isDragging.value = false;
    const file = e.dataTransfer?.files?.[0] || null;
    handleFileSelected(file);
};

const clearFile = () => {
    selectedFile.value = null;
    backupManifest.value = null;
    inspectError.value = '';
    restoreForm.backup_file = null;
    if (fileInputRef.value) {
        fileInputRef.value.value = '';
    }
};

const formatBytes = (bytes) => {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    let val = bytes;
    while (val >= 1024 && i < units.length - 1) {
        val /= 1024;
        i++;
    }
    return `${val.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
};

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

const submitRestore = async () => {
    if (!restoreForm.backup_file) {
        toast.warning('Silakan pilih file backup (.json.gz) terlebih dahulu.');
        return;
    }
    if (inspectError.value) {
        toast.error(inspectError.value);
        return;
    }

    const ok = await confirmDialog({
        title: 'Restore Data dari Backup?',
        message:
            'Data Router/NAS, Profile, Voucher, PPPoE, Template, Logo, dan FreeRADIUS saat ini akan diganti dengan isi file backup. Pastikan Anda sudah memilih file yang benar.',
        detail: selectedFile.value?.name || '',
        confirmText: 'Ya, Restore Sekarang',
        variant: 'danger',
    });

    if (!ok) return;

    restoreForm.post('/radius/backup/restore', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            clearFile();
            restoreForm.new_radius_server_ip = '';
            restoreForm.push_mikrotik = false;
        },
    });
};

const summaryCards = computed(() => [
    { label: 'Router & NAS', value: props.panel.routers, sub: `${props.radius.nas} di FreeRADIUS`, icon: Server, color: 'text-indigo-600 dark:text-indigo-400 bg-indigo-500/10' },
    { label: 'Profiles', value: props.panel.profiles, sub: `${props.radius.radgroupreply} group attr`, icon: Layers, color: 'text-cyan-600 dark:text-cyan-400 bg-cyan-500/10' },
    { label: 'Voucher Hotspot', value: props.panel.vouchers, sub: `${props.radius.radcheck} radcheck`, icon: Users, color: 'text-emerald-600 dark:text-emerald-400 bg-emerald-500/10' },
    { label: 'Users PPPoE', value: props.panel.pppoe_users, sub: `${props.radius.radacct} radacct`, icon: Radio, color: 'text-violet-600 dark:text-violet-400 bg-violet-500/10' },
    { label: 'Template & Logo', value: `${props.panel.templates} / ${props.panel.logos}`, sub: `${props.panel.settings} settings`, icon: Image, color: 'text-amber-600 dark:text-amber-400 bg-amber-500/10' },
]);
</script>

<template>
    <Head title="Backup & Restore" />

    <AppLayout title="Backup & Restore">
        <div class="space-y-6">
            <!-- Header Banner -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-5 shadow-xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-start gap-3.5">
                    <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#14C3D6] text-white flex items-center justify-center shrink-0 shadow-md shadow-[#562FD6]/25">
                        <Archive class="w-5 h-5" />
                    </div>
                    <div>
                        <h1 class="text-lg font-bold text-slate-900 dark:text-white leading-tight">
                            Backup &amp; Restore (Migrasi VM)
                        </h1>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                            Ekspor seluruh data Panel, FreeRADIUS, dan file Logo dalam satu arsip portabel — siap di-restore di VM baru tanpa setting ulang dari awal.
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <span
                        :class="[
                            'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold',
                            radiusConnected
                                ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                : 'bg-rose-500/10 text-rose-700 dark:text-rose-300',
                        ]"
                    >
                        <Database class="w-3.5 h-3.5" />
                        {{ radiusConnected ? 'FreeRADIUS DB Online' : 'FreeRADIUS DB Offline' }}
                    </span>
                    <button
                        type="button"
                        @click="router.reload({ preserveScroll: true })"
                        class="p-2 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors cursor-pointer"
                        title="Refresh statistik"
                    >
                        <RefreshCw class="w-4 h-4" />
                    </button>
                </div>
            </div>

            <!-- Live Summary Stats -->
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3.5">
                <div
                    v-for="card in summaryCards"
                    :key="card.label"
                    class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-4 shadow-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                            {{ card.label }}
                        </span>
                        <div :class="['w-8 h-8 rounded-xl flex items-center justify-center', card.color]">
                            <component :is="card.icon" class="w-4 h-4" />
                        </div>
                    </div>
                    <div class="mt-2 text-2xl font-extrabold text-slate-900 dark:text-white tracking-tight">
                        {{ card.value }}
                    </div>
                    <div class="text-[11px] text-slate-400 mt-0.5">{{ card.sub }}</div>
                </div>
            </div>

            <!-- Main Two-Column Grid: Backup & Restore -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <!-- BACKUP CARD -->
                <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-6 shadow-xs flex flex-col justify-between gap-5">
                    <div class="space-y-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-cyan-500/12 text-cyan-600 dark:text-cyan-400 flex items-center justify-center">
                                <HardDriveDownload class="w-5 h-5" />
                            </div>
                            <div>
                                <h2 class="text-base font-bold text-slate-900 dark:text-white">
                                    1. Buat Backup Data
                                </h2>
                                <p class="text-xs text-slate-500 dark:text-slate-400">
                                    Unduh arsip terkompresi <code class="font-mono">.json.gz</code> berisi semua data &amp; konfigurasi.
                                </p>
                            </div>
                        </div>

                        <div class="rounded-xl bg-slate-50 dark:bg-[#0e1427] border border-slate-200/80 dark:border-slate-800 p-4 space-y-2 text-xs text-slate-600 dark:text-slate-300">
                            <div class="font-semibold text-slate-800 dark:text-slate-100 flex items-center gap-1.5">
                                <ShieldCheck class="w-4 h-4 text-emerald-500" />
                                Isi Backup Portabel (Lintas VM &amp; Beda APP_KEY):
                            </div>
                            <ul class="space-y-1 pl-5 list-disc text-[11.5px] text-slate-600 dark:text-slate-400">
                                <li>Seluruh <strong>Router &amp; NAS</strong> (termasuk kredensial API &amp; RADIUS secret, otomatis dienkripsi ulang saat restore di VM baru).</li>
                                <li>Seluruh <strong>Profile</strong> Hotspot &amp; PPPoE, <strong>Voucher Hotspot</strong>, dan <strong>Users PPPoE</strong>.</li>
                                <li>Seluruh <strong>Template Voucher</strong>, <strong>Pengaturan Branding</strong>, dan <strong>File Gambar Logo</strong>.</li>
                                <li>Tabel <strong>FreeRADIUS</strong> (<code class="font-mono">nas</code>, <code class="font-mono">radcheck</code>, <code class="font-mono">radreply</code>, <code class="font-mono">radgroup*</code>, <code class="font-mono">radusergroup</code>).</li>
                            </ul>
                        </div>

                        <!-- Export Options -->
                        <div class="space-y-2.5">
                            <label class="flex items-start gap-3 p-3 rounded-xl border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800/40 cursor-pointer transition-colors">
                                <input
                                    v-model="includeRadacct"
                                    type="checkbox"
                                    class="mt-0.5 w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] focus:ring-[#562FD6]/30"
                                />
                                <div>
                                    <div class="text-xs font-semibold text-slate-800 dark:text-slate-100">
                                        Sertakan riwayat accounting FreeRADIUS (<code class="font-mono">radacct</code>)
                                    </div>
                                    <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">
                                        Direkomendasikan agar status voucher terpakai, trafik, dan history sesi ikut terbawa ke VM baru.
                                    </p>
                                </div>
                            </label>

                            <label class="flex items-start gap-3 p-3 rounded-xl border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800/40 cursor-pointer transition-colors">
                                <input
                                    v-model="includeUsers"
                                    type="checkbox"
                                    class="mt-0.5 w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] focus:ring-[#562FD6]/30"
                                />
                                <div>
                                    <div class="text-xs font-semibold text-slate-800 dark:text-slate-100">
                                        Sertakan akun login admin/operator panel
                                    </div>
                                    <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">
                                        Opsional — matikan jika ingin memakai akun admin baru yang dibuat saat install di VM tujuan.
                                    </p>
                                </div>
                            </label>
                        </div>
                    </div>

                    <!-- Native Form POST for reliable binary download -->
                    <form ref="downloadFormRef" method="POST" action="/radius/backup/download">
                        <input type="hidden" name="_token" :value="csrfToken" />
                        <input type="hidden" name="include_radacct" :value="includeRadacct ? 1 : 0" />
                        <input type="hidden" name="include_users" :value="includeUsers ? 1 : 0" />
                        <button
                            type="button"
                            :disabled="downloading"
                            @click="triggerDownload"
                            class="w-full inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl font-bold text-sm text-white bg-gradient-to-r from-[#0EA5C6] to-[#14C3D6] hover:brightness-105 shadow-md shadow-cyan-500/20 disabled:opacity-60 transition-all cursor-pointer"
                        >
                            <Loader2 v-if="downloading" class="w-4 h-4 animate-spin" />
                            <Download v-else class="w-4 h-4" />
                            <span>{{ downloading ? 'Menyiapkan File Backup...' : 'Download File Backup (.json.gz)' }}</span>
                        </button>
                    </form>
                </div>

                <!-- RESTORE CARD -->
                <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-6 shadow-xs flex flex-col justify-between gap-5">
                    <div class="space-y-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA] flex items-center justify-center">
                                <HardDriveUpload class="w-5 h-5" />
                            </div>
                            <div>
                                <h2 class="text-base font-bold text-slate-900 dark:text-white">
                                    2. Restore dari Backup
                                </h2>
                                <p class="text-xs text-slate-500 dark:text-slate-400">
                                    Unggah file <code class="font-mono">.json.gz</code> dari VM lama untuk memulihkan seluruh konfigurasi.
                                </p>
                            </div>
                        </div>

                        <!-- Dropzone -->
                        <div
                            @dragover.prevent="isDragging = true"
                            @dragleave.prevent="isDragging = false"
                            @drop.prevent="onDrop"
                            @click="fileInputRef?.click()"
                            :class="[
                                'rounded-xl border-2 border-dashed p-5 text-center cursor-pointer transition-all',
                                isDragging
                                    ? 'border-[#562FD6] bg-[#562FD6]/10'
                                    : selectedFile
                                        ? 'border-emerald-400/70 bg-emerald-500/5'
                                        : 'border-slate-300 dark:border-slate-700 hover:border-[#562FD6]/60 hover:bg-slate-50 dark:hover:bg-slate-800/40',
                            ]"
                        >
                            <input
                                ref="fileInputRef"
                                type="file"
                                accept=".gz,.json,.json.gz,application/gzip,application/json"
                                class="hidden"
                                @change="onFileInputChange"
                            />

                            <div v-if="inspecting" class="flex flex-col items-center gap-2 py-2">
                                <Loader2 class="w-7 h-7 text-[#562FD6] animate-spin" />
                                <p class="text-xs font-semibold text-slate-600 dark:text-slate-300">Memeriksa isi file backup...</p>
                            </div>

                            <div v-else-if="selectedFile" class="flex items-center justify-between gap-3 text-left">
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-10 h-10 rounded-xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                                        <FileArchive class="w-5 h-5" />
                                    </div>
                                    <div class="min-w-0">
                                        <div class="text-xs font-bold text-slate-900 dark:text-white truncate">
                                            {{ selectedFile.name }}
                                        </div>
                                        <div class="text-[11px] text-slate-500 dark:text-slate-400">
                                            {{ formatBytes(selectedFile.size) }}
                                        </div>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    @click.stop="clearFile"
                                    class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-rose-600 hover:bg-rose-500/10 cursor-pointer shrink-0"
                                >
                                    Ganti
                                </button>
                            </div>

                            <div v-else class="flex flex-col items-center gap-1.5 py-1">
                                <Upload class="w-7 h-7 text-slate-400" />
                                <p class="text-xs font-semibold text-slate-700 dark:text-slate-200">
                                    Klik untuk pilih file atau drag &amp; drop di sini
                                </p>
                                <p class="text-[11px] text-slate-400">
                                    Mendukung <code class="font-mono">.json.gz</code> atau <code class="font-mono">.json</code> (maks. 50 MB)
                                </p>
                            </div>
                        </div>

                        <!-- Inspect Error -->
                        <div
                            v-if="inspectError"
                            class="rounded-xl bg-rose-500/10 border border-rose-500/30 p-3 flex items-start gap-2.5 text-xs text-rose-700 dark:text-rose-300"
                        >
                            <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
                            <span>{{ inspectError }}</span>
                        </div>

                        <!-- Inspected Manifest Preview -->
                        <div
                            v-if="backupManifest"
                            class="rounded-xl bg-emerald-500/[0.07] border border-emerald-500/30 p-3.5 space-y-2"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-1.5 text-xs font-bold text-emerald-700 dark:text-emerald-300">
                                    <CheckCircle2 class="w-4 h-4" />
                                    File Backup Valid
                                </div>
                                <span class="text-[11px] text-slate-500 dark:text-slate-400">
                                    {{ formatDate(backupManifest.created_at) }}
                                </span>
                            </div>
                            <div class="grid grid-cols-3 gap-2 text-[11px] text-slate-700 dark:text-slate-300">
                                <div>Router/NAS: <strong>{{ backupManifest.counts?.routers ?? 0 }}</strong></div>
                                <div>Profile: <strong>{{ backupManifest.counts?.service_packages ?? 0 }}</strong></div>
                                <div>Voucher: <strong>{{ backupManifest.counts?.vouchers ?? 0 }}</strong></div>
                                <div>PPPoE: <strong>{{ backupManifest.counts?.pppoe_users ?? 0 }}</strong></div>
                                <div>Template: <strong>{{ backupManifest.counts?.voucher_templates ?? 0 }}</strong></div>
                                <div>File Logo: <strong>{{ backupManifest.counts?.logo_files ?? 0 }}</strong></div>
                                <div>radcheck: <strong>{{ backupManifest.counts?.radcheck ?? 0 }}</strong></div>
                                <div>radacct: <strong>{{ backupManifest.counts?.radacct ?? 0 }}</strong></div>
                                <div>Users: <strong>{{ backupManifest.counts?.users ?? 0 }}</strong></div>
                            </div>
                        </div>

                        <!-- Restore Options -->
                        <div class="space-y-2.5">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                <label class="flex items-center gap-2.5 p-2.5 rounded-xl border border-slate-200 dark:border-slate-800 cursor-pointer text-xs font-medium text-slate-700 dark:text-slate-200">
                                    <input
                                        v-model="restoreForm.restore_radius"
                                        type="checkbox"
                                        class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]"
                                    />
                                    <span>Restore DB FreeRADIUS</span>
                                </label>

                                <label class="flex items-center gap-2.5 p-2.5 rounded-xl border border-slate-200 dark:border-slate-800 cursor-pointer text-xs font-medium text-slate-700 dark:text-slate-200">
                                    <input
                                        v-model="restoreForm.restore_radacct"
                                        :disabled="!restoreForm.restore_radius"
                                        type="checkbox"
                                        class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6] disabled:opacity-40"
                                    />
                                    <span>Restore History (<code class="font-mono">radacct</code>)</span>
                                </label>
                            </div>

                            <label class="flex items-center gap-2.5 p-2.5 rounded-xl border border-slate-200 dark:border-slate-800 cursor-pointer text-xs font-medium text-slate-700 dark:text-slate-200">
                                <input
                                    v-model="restoreForm.restore_users"
                                    type="checkbox"
                                    class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]"
                                />
                                <span>Restore akun admin/operator dari backup <span class="text-slate-400 font-normal">(akun aktif saat ini tetap aman)</span></span>
                            </label>

                            <!-- Optional New VM IP Override -->
                            <div class="rounded-xl border border-[#562FD6]/25 bg-[#562FD6]/[0.04] dark:bg-[#562FD6]/10 p-3.5 space-y-2.5">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-800 dark:text-slate-100 mb-1">
                                        IP Server FreeRADIUS VM Baru <span class="font-normal text-slate-400">(Opsional jika IP VM berubah)</span>
                                    </label>
                                    <input
                                        v-model="restoreForm.new_radius_server_ip"
                                        type="text"
                                        :placeholder="defaultRadiusServerIp ? `Contoh: ${defaultRadiusServerIp}` : 'Kosongkan jika IP server tidak berubah'"
                                        class="w-full px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0e1427] text-xs font-mono text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#562FD6]/30"
                                    />
                                </div>
                                <label
                                    v-if="restoreForm.new_radius_server_ip.trim()"
                                    class="flex items-center gap-2.5 cursor-pointer text-xs text-slate-700 dark:text-slate-200"
                                >
                                    <input
                                        v-model="restoreForm.push_mikrotik"
                                        type="checkbox"
                                        class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]"
                                    />
                                    <span>Sekalian update <code class="font-mono">/radius</code> di semua MikroTik aktif ke IP baru ini via API</span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        :disabled="!selectedFile || !!inspectError || inspecting || restoreForm.processing"
                        @click="submitRestore"
                        class="w-full inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl font-bold text-sm text-white bg-gradient-to-r from-[#562FD6] to-[#6F4AE6] hover:brightness-105 shadow-md shadow-[#562FD6]/25 disabled:opacity-50 disabled:cursor-not-allowed transition-all cursor-pointer"
                    >
                        <Loader2 v-if="restoreForm.processing" class="w-4 h-4 animate-spin" />
                        <Upload v-else class="w-4 h-4" />
                        <span>{{ restoreForm.processing ? 'Sedang Memulihkan Data...' : 'Mulai Restore Data' }}</span>
                    </button>
                </div>
            </div>

            <!-- Migration Guide Strip -->
            <div class="rounded-2xl bg-white dark:bg-[#141a33] border border-slate-200/80 dark:border-slate-800/80 p-5 shadow-xs">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-3">
                    Alur Cepat Pindah ke VM Baru
                </h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
                    <div class="flex items-start gap-3">
                        <span class="w-6 h-6 rounded-full bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 font-bold flex items-center justify-center shrink-0">1</span>
                        <div>
                            <div class="font-bold text-slate-800 dark:text-slate-100">Backup di VM Lama</div>
                            <p class="text-slate-500 dark:text-slate-400 mt-0.5">Klik <strong>Download File Backup (.json.gz)</strong> di panel VM lama dan simpan file-nya di komputer Anda.</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="w-6 h-6 rounded-full bg-indigo-500/15 text-indigo-600 dark:text-indigo-400 font-bold flex items-center justify-center shrink-0">2</span>
                        <div>
                            <div class="font-bold text-slate-800 dark:text-slate-100">Install Panel di VM Baru</div>
                            <p class="text-slate-500 dark:text-slate-400 mt-0.5">Jalankan <code class="font-mono">install.sh</code> di Ubuntu/Debian baru, buat akun admin, lalu login ke panel.</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="w-6 h-6 rounded-full bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 font-bold flex items-center justify-center shrink-0">3</span>
                        <div>
                            <div class="font-bold text-slate-800 dark:text-slate-100">Restore &amp; Langsung Jalan</div>
                            <p class="text-slate-500 dark:text-slate-400 mt-0.5">Upload file backup di sini (isi IP VM baru jika berubah). Semua router, profile, voucher, logo &amp; FreeRADIUS otomatis pulih.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
