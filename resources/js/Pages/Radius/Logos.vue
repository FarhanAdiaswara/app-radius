<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Check,
    Copy,
    Image as ImageIcon,
    Loader2,
    Save,
    Sparkles,
    Star,
    Trash2,
    Upload,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { useConfirm } from '../../Composables/useConfirm';
import { useToast } from '../../Composables/useToast';

const { confirm: confirmDialog } = useConfirm();
const toast = useToast();

const props = defineProps({
    logos: { type: Array, default: () => [] },
    routers: { type: Array, default: () => [] },
    branding: {
        type: Object,
        default: () => ({
            hotspot_name: 'HANS NETWORK',
            dns_name: 'hansnetwork.net',
            currency: 'Rp',
            wifi_ssid: 'HANS NETWORK',
        }),
    },
});

const previewSrc = ref(null);
const copiedId = ref(null);

const uploadForm = useForm({
    logo: null,
    name: '',
    router_id: '',
    is_default: true,
});

const brandingForm = useForm({
    hotspot_name: props.branding.hotspot_name || 'HANS NETWORK',
    dns_name: props.branding.dns_name || 'hansnetwork.net',
    currency: props.branding.currency || 'Rp',
    wifi_ssid: props.branding.wifi_ssid || 'HANS NETWORK',
});

const handleFileChange = (event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    uploadForm.logo = file;
    if (!uploadForm.name) {
        uploadForm.name = file.name.replace(/\.[^/.]+$/, '');
    }
    const reader = new FileReader();
    reader.onload = (e) => {
        previewSrc.value = e.target?.result;
    };
    reader.readAsDataURL(file);
};

const submitUpload = () => {
    uploadForm.post('/radius/logos', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            uploadForm.reset();
            previewSrc.value = null;
        },
    });
};

const submitBranding = () => {
    brandingForm.post('/radius/logos/branding', {
        preserveScroll: true,
    });
};

const setAsDefault = (logo) => {
    router.post(`/radius/logos/${logo.id}/default`, {}, { preserveScroll: true });
};

const deleteLogo = async (logo) => {
    const ok = await confirmDialog({
        title: 'Hapus Logo Voucher?',
        message: 'File logo ini akan dihapus permanen dari penyimpanan.',
        detail: `${logo.name} (${logo.filename})`,
        confirmText: 'Ya, Hapus Logo',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/logos/${logo.id}`, { preserveScroll: true });
};

const copyLogoUrl = async (logo) => {
    try {
        const fullUrl = logo.url.startsWith('http') ? logo.url : `${window.location.origin}${logo.url}`;
        await navigator.clipboard.writeText(fullUrl);
        copiedId.value = logo.id;
        toast.success('URL logo berhasil disalin ke clipboard.');
        setTimeout(() => {
            if (copiedId.value === logo.id) copiedId.value = null;
        }, 2000);
    } catch {
        toast.error('Gagal menyalin URL ke clipboard.');
    }
};

const formatSize = (bytes) => {
    const n = Number(bytes || 0);
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / (1024 * 1024)).toFixed(2)} MB`;
};
</script>

<template>
    <Head title="Upload Logo &amp; Branding" />

    <AppLayout title="Upload Logo &amp; Identitas Hotspot">
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
            <!-- Left: Upload Form + Branding Settings -->
            <div class="xl:col-span-5 space-y-5">
                <!-- Upload Logo Card -->
                <div class="air-card p-6">
                    <div class="flex items-center gap-2.5 mb-4">
                        <div class="w-9 h-9 rounded-xl bg-indigo-500/15 text-indigo-500 flex items-center justify-center">
                            <Upload class="w-5 h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Upload Logo Voucher</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Format PNG, JPG, atau WEBP (maks. 2 MB) — otomatis dipakai di Template &amp; Print Voucher.
                            </p>
                        </div>
                    </div>

                    <form class="space-y-3.5" @submit.prevent="submitUpload">
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                Pilih Gambar Logo
                            </label>
                            <label class="flex flex-col items-center justify-center w-full h-36 rounded-xl border-2 border-dashed border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/70 hover:border-indigo-500 transition-colors cursor-pointer p-3">
                                <img
                                    v-if="previewSrc"
                                    :src="previewSrc"
                                    alt="Preview logo"
                                    class="max-h-24 max-w-full object-contain"
                                />
                                <div v-else class="flex flex-col items-center text-slate-400 dark:text-slate-500">
                                    <ImageIcon class="w-7 h-7 mb-1.5" />
                                    <span class="text-xs font-medium text-slate-600 dark:text-slate-300">Klik untuk pilih file logo</span>
                                    <span class="text-[11px] mt-0.5">PNG transparan disarankan (mis. 300×80 px)</span>
                                </div>
                                <input
                                    type="file"
                                    accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp"
                                    class="hidden"
                                    @change="handleFileChange"
                                />
                            </label>
                            <p v-if="uploadForm.errors.logo" class="text-xs text-rose-500 mt-1">{{ uploadForm.errors.logo }}</p>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nama Logo</label>
                            <input
                                v-model="uploadForm.name"
                                type="text"
                                placeholder="Logo Hans Network"
                                class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                            />
                        </div>

                        <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer">
                            <input v-model="uploadForm.is_default" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 text-indigo-600" />
                            <span>Jadikan logo utama (default) pada cetak voucher</span>
                        </label>

                        <button
                            type="submit"
                            :disabled="uploadForm.processing || !uploadForm.logo"
                            class="w-full inline-flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white disabled:opacity-50 cursor-pointer"
                        >
                            <Loader2 v-if="uploadForm.processing" class="w-4 h-4 animate-spin" />
                            <Upload v-else class="w-4 h-4" />
                            <span>{{ uploadForm.processing ? 'Mengupload...' : 'Upload Logo' }}</span>
                        </button>
                    </form>
                </div>

                <!-- Hotspot Branding Card -->
                <div class="air-card p-6">
                    <div class="flex items-center gap-2.5 mb-4">
                        <div class="w-9 h-9 rounded-xl bg-cyan-500/15 text-cyan-500 flex items-center justify-center">
                            <Sparkles class="w-5 h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Branding Hotspot &amp; DNS Login</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Digunakan otomatis untuk variabel template voucher dan URL QR Code login.
                            </p>
                        </div>
                    </div>

                    <form class="space-y-3" @submit.prevent="submitBranding">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nama Hotspot</label>
                                <input
                                    v-model="brandingForm.hotspot_name"
                                    type="text"
                                    required
                                    class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">DNS Login MikroTik</label>
                                <input
                                    v-model="brandingForm.dns_name"
                                    type="text"
                                    required
                                    placeholder="hansnetwork.net"
                                    class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nama SSID WiFi</label>
                                <input
                                    v-model="brandingForm.wifi_ssid"
                                    type="text"
                                    required
                                    class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Mata Uang</label>
                                <input
                                    v-model="brandingForm.currency"
                                    type="text"
                                    required
                                    class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                                />
                            </div>
                        </div>

                        <button
                            type="submit"
                            :disabled="brandingForm.processing"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold bg-emerald-600 hover:bg-emerald-500 text-white disabled:opacity-50 cursor-pointer"
                        >
                            <Loader2 v-if="brandingForm.processing" class="w-4 h-4 animate-spin" />
                            <Save v-else class="w-4 h-4" />
                            <span>Simpan Branding</span>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Right: Uploaded Logo Gallery -->
            <div class="xl:col-span-7">
                <div class="air-card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-bold text-slate-900 dark:text-white">
                            Daftar Logo Tersimpan ({{ logos.length }})
                        </h2>
                        <span class="text-xs text-slate-500 dark:text-slate-400">
                            Disimpan di <code class="font-mono">storage/app/public/logos</code>
                        </span>
                    </div>

                    <div v-if="logos.length === 0" class="py-14 text-center text-slate-400 dark:text-slate-500">
                        <ImageIcon class="w-10 h-10 mx-auto mb-2 opacity-50" />
                        <p class="text-sm font-medium text-slate-600 dark:text-slate-300">Belum ada logo yang diupload</p>
                        <p class="text-xs mt-1">Upload logo di formulir sebelah kiri untuk ditampilkan pada voucher.</p>
                    </div>

                    <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div
                            v-for="logo in logos"
                            :key="logo.id"
                            :class="[
                                'rounded-xl border p-4 transition-all',
                                logo.is_default
                                    ? 'border-indigo-500/60 bg-indigo-50/40 dark:bg-indigo-500/5'
                                    : 'border-slate-200 dark:border-slate-800 bg-slate-50/60 dark:bg-slate-900/50',
                            ]"
                        >
                            <!-- Preview box (neutral white card so print logos look accurate) -->
                            <div class="h-24 rounded-lg bg-white border border-slate-200 flex items-center justify-center p-3 mb-3">
                                <img :src="logo.url" :alt="logo.name" class="max-h-full max-w-full object-contain" />
                            </div>

                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-sm font-bold text-slate-900 dark:text-white truncate flex items-center gap-1.5">
                                        <span class="truncate">{{ logo.name }}</span>
                                        <span
                                            v-if="logo.is_default"
                                            class="shrink-0 inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-indigo-600 text-white"
                                        >
                                            <Star class="w-2.5 h-2.5 fill-current" /> Aktif
                                        </span>
                                    </div>
                                    <div class="text-[11px] font-mono text-slate-500 dark:text-slate-400 truncate mt-0.5">
                                        {{ logo.filename }} • {{ formatSize(logo.size_bytes) }}
                                    </div>
                                    <div v-if="logo.router" class="text-[11px] text-cyan-600 dark:text-cyan-400 mt-0.5">
                                        Router: {{ logo.router.name }}
                                    </div>
                                </div>
                            </div>

                            <div class="mt-3 pt-3 border-t border-slate-200/80 dark:border-slate-800 flex items-center justify-between gap-2">
                                <div class="flex items-center gap-1.5">
                                    <button
                                        v-if="!logo.is_default"
                                        type="button"
                                        @click="setAsDefault(logo)"
                                        class="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-indigo-500/10 hover:bg-indigo-600 hover:text-white text-indigo-600 dark:text-indigo-400 transition-colors cursor-pointer"
                                    >
                                        Jadikan Utama
                                    </button>
                                    <button
                                        type="button"
                                        @click="copyLogoUrl(logo)"
                                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-medium border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                                    >
                                        <Check v-if="copiedId === logo.id" class="w-3 h-3 text-emerald-500" />
                                        <Copy v-else class="w-3 h-3" />
                                        <span>{{ copiedId === logo.id ? 'Disalin' : 'URL' }}</span>
                                    </button>
                                </div>

                                <button
                                    type="button"
                                    @click="deleteLogo(logo)"
                                    class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-500/15 transition-colors cursor-pointer"
                                    title="Hapus logo"
                                >
                                    <Trash2 class="w-3.5 h-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
