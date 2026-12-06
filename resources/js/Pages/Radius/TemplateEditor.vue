<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Code2,
    Eye,
    Loader2,
    Plus,
    QrCode,
    RotateCcw,
    Save,
    Star,
    Trash2,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppModal from '../../Components/AppModal.vue';
import AppSelect from '../../Components/AppSelect.vue';
import { TEMPLATE_VARIABLES, renderVoucherHtml } from '../../Utils/voucherRenderer';
import { useConfirm } from '../../Composables/useConfirm';

const { confirm: confirmDialog } = useConfirm();

const props = defineProps({
    templates: { type: Array, default: () => [] },
    activeTemplateId: { type: Number, default: null },
    branding: { type: Object, default: () => ({ hotspot_name: 'HANS NETWORK', dns_name: 'hansnetwork.net', currency: 'Rp' }) },
    logoUrl: { type: String, default: '' },
});

const previewModeOptions = [
    { value: 'vc', label: 'Mode Voucher (vc)' },
    { value: 'up', label: 'User & Pass (up)' },
];

const previewPriceOptions = [
    { value: 2000, label: 'Rp 2.000' },
    { value: 3000, label: 'Rp 3.000' },
    { value: 5000, label: 'Rp 5.000' },
    { value: 10000, label: 'Rp 10.000' },
    { value: 20000, label: 'Rp 20.000' },
    { value: 50000, label: 'Rp 50.000' },
];

const previewValidityOptions = [
    { value: '3h', label: '3 Jam (3h)' },
    { value: '6h', label: '6 Jam (6h)' },
    { value: '1d', label: '1 Hari (1d)' },
    { value: '7d', label: '7 Hari (7d)' },
    { value: '30d', label: '30 Hari (30d)' },
];

const selectedId = ref(props.activeTemplateId || props.templates[0]?.id || null);
const activeCodeTab = ref('html'); // 'html' | 'css'
const previewQr = ref(true);
const previewMode = ref('vc'); // 'vc' | 'up'
const previewPrice = ref(5000);
const previewValidity = ref('1d');
const renderedPreview = ref('');

const safePreviewCss = computed(() =>
    String(form.css_content || '')
        .replace(/<\s*\/?\s*(?:style|script)\b[^>]*>/gi, '')
        .replace(/@import\b[^;]*;?/gi, '')
        .replace(/expression\s*\(/gi, 'blocked(')
        .replace(/url\s*\(\s*["']?\s*(?:javascript|vbscript)\s*:/gi, 'url(#blocked:')
);
const showCreateModal = ref(false);

const selectedTemplate = computed(() =>
    props.templates.find((t) => t.id === selectedId.value) || props.templates[0] || null
);

const form = useForm({
    name: '',
    html_content: '',
    css_content: '',
    is_default: false,
});

const createForm = useForm({
    name: '',
    type: 'custom',
    html_content: '',
    css_content: '',
    is_default: false,
});

const hydrateForm = (tpl) => {
    if (!tpl) return;
    form.name = tpl.name;
    form.html_content = tpl.html_content || '';
    form.css_content = tpl.css_content || '';
    form.is_default = Boolean(tpl.is_default);
};

watch(
    selectedTemplate,
    (tpl) => {
        hydrateForm(tpl);
    },
    { immediate: true }
);

watch(
    () => props.activeTemplateId,
    (id) => {
        if (id) selectedId.value = id;
    }
);

const refreshPreview = async () => {
    const sampleVoucher = {
        username: previewMode.value === 'vc' ? 'HN8K4P' : 'user01',
        password: previewMode.value === 'vc' ? 'HN8K4P' : 'pass99',
        user_mode: previewMode.value,
        price: previewPrice.value,
        validity: previewValidity.value,
        time_limit: previewValidity.value,
        data_limit: 'Unlimited',
        rate_limit: '5M/5M',
        profile: 'Hotspot-5M',
        comment: 'Batch-Demo',
    };

    renderedPreview.value = await renderVoucherHtml(form.html_content, sampleVoucher, {
        branding: props.branding,
        logoUrl: props.logoUrl,
        showQr: previewQr.value,
        num: 1,
    });
};

watch(
    () => [form.html_content, previewQr.value, previewMode.value, previewPrice.value, previewValidity.value, props.logoUrl],
    () => {
        refreshPreview();
    },
    { immediate: true }
);

onMounted(() => {
    refreshPreview();
});

const insertVariable = (token) => {
    if (activeCodeTab.value !== 'html') activeCodeTab.value = 'html';
    form.html_content = `${form.html_content}${token}`;
};

const saveTemplate = () => {
    if (!selectedTemplate.value) return;
    form.put(`/radius/templates/${selectedTemplate.value.id}`, {
        preserveScroll: true,
    });
};

const resetTemplate = async () => {
    if (!selectedTemplate.value) return;
    const ok = await confirmDialog({
        title: 'Reset Template ke Bawaan?',
        message: 'Semua perubahan kode HTML & CSS pada template ini akan dikembalikan ke preset bawaan Mikhmon.',
        detail: selectedTemplate.value.name,
        confirmText: 'Ya, Reset Bawaan',
        variant: 'warning',
    });
    if (!ok) return;
    router.post(`/radius/templates/${selectedTemplate.value.id}/reset`, {}, { preserveScroll: true });
};

const deleteTemplate = async () => {
    if (!selectedTemplate.value || selectedTemplate.value.is_system) return;
    const ok = await confirmDialog({
        title: 'Hapus Template Kustom?',
        message: 'Template kustom ini akan dihapus permanen.',
        detail: selectedTemplate.value.name,
        confirmText: 'Ya, Hapus Template',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/radius/templates/${selectedTemplate.value.id}`, { preserveScroll: true });
};

const openDuplicateModal = () => {
    createForm.name = `${form.name} (Copy)`;
    createForm.type = 'custom';
    createForm.html_content = form.html_content;
    createForm.css_content = form.css_content;
    createForm.is_default = false;
    showCreateModal.value = true;
};

const submitCreate = () => {
    createForm.post('/radius/templates', {
        preserveScroll: true,
        onSuccess: () => {
            showCreateModal.value = false;
        },
    });
};
</script>

<template>
    <Head title="Template Editor Voucher" />

    <AppLayout title="Template Editor Voucher">
        <div class="space-y-5">
            <!-- Top Template Switcher Bar -->
            <div class="air-card p-5 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-for="tpl in templates"
                        :key="tpl.id"
                        type="button"
                        @click="selectedId = tpl.id"
                        :class="[
                            'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border transition-all cursor-pointer',
                            selectedId === tpl.id
                                ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                                : 'bg-slate-50 dark:bg-slate-900 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-indigo-500/50',
                        ]"
                    >
                        <Star v-if="tpl.is_default" class="w-3 h-3 fill-current" />
                        <span>{{ tpl.name }}</span>
                    </button>

                    <button
                        type="button"
                        @click="openDuplicateModal"
                        class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl text-xs font-semibold border border-dashed border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-indigo-500 hover:text-indigo-500 cursor-pointer"
                    >
                        <Plus class="w-3.5 h-3.5" />
                        <span>Duplikat / Baru</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-if="selectedTemplate?.is_system"
                        type="button"
                        @click="resetTemplate"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        <RotateCcw class="w-3.5 h-3.5" />
                        <span>Reset Bawaan</span>
                    </button>

                    <button
                        v-if="selectedTemplate && !selectedTemplate.is_system"
                        type="button"
                        @click="deleteTemplate"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-rose-500/10 hover:bg-rose-500/20 text-rose-600 dark:text-rose-400 border border-rose-500/20 cursor-pointer"
                    >
                        <Trash2 class="w-3.5 h-3.5" />
                        <span>Hapus</span>
                    </button>

                    <button
                        type="button"
                        :disabled="form.processing"
                        @click="saveTemplate"
                        class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white disabled:opacity-60 cursor-pointer"
                    >
                        <Loader2 v-if="form.processing" class="w-3.5 h-3.5 animate-spin" />
                        <Save v-else class="w-3.5 h-3.5" />
                        <span>Simpan Template</span>
                    </button>
                </div>
            </div>

            <!-- Main Split Workspace: Code Editor + Live Preview -->
            <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
                <!-- Left: HTML / CSS Code Editor -->
                <div class="xl:col-span-7 space-y-4">
                    <div class="air-card p-5 space-y-3.5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="flex-1">
                                <label class="block text-[11px] font-semibold uppercase tracking-wider text-slate-400 mb-1">
                                    Nama Template
                                </label>
                                <input
                                    v-model="form.name"
                                    type="text"
                                    class="w-full px-3 py-1.5 rounded-xl text-sm font-semibold border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40"
                                />
                            </div>
                            <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 dark:text-slate-300 pt-4 cursor-pointer">
                                <input v-model="form.is_default" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 text-indigo-600" />
                                <span>Jadikan Default Cetak</span>
                            </label>
                        </div>

                        <!-- HTML / CSS Tab Switcher -->
                        <div class="flex items-center justify-between border-b border-slate-200 dark:border-slate-800 pb-2">
                            <div class="inline-flex rounded-xl bg-slate-100 dark:bg-slate-900 p-1">
                                <button
                                    type="button"
                                    @click="activeCodeTab = 'html'"
                                    :class="[
                                        'px-3 py-1 rounded-lg text-xs font-semibold cursor-pointer',
                                        activeCodeTab === 'html'
                                            ? 'bg-white dark:bg-indigo-600 text-slate-900 dark:text-white shadow-xs'
                                            : 'text-slate-500 dark:text-slate-400',
                                    ]"
                                >
                                    HTML Template
                                </button>
                                <button
                                    type="button"
                                    @click="activeCodeTab = 'css'"
                                    :class="[
                                        'px-3 py-1 rounded-lg text-xs font-semibold cursor-pointer',
                                        activeCodeTab === 'css'
                                            ? 'bg-white dark:bg-indigo-600 text-slate-900 dark:text-white shadow-xs'
                                            : 'text-slate-500 dark:text-slate-400',
                                    ]"
                                >
                                    CSS Styling
                                </button>
                            </div>
                            <span class="text-[11px] text-slate-400 flex items-center gap-1">
                                <Code2 class="w-3.5 h-3.5" /> Blok kondisional: <code class="font-mono">&#123;&#123;#if_qr&#125;&#125;</code>, <code class="font-mono">&#123;&#123;#if_vc&#125;&#125;</code>, <code class="font-mono">&#123;&#123;#if_up&#125;&#125;</code>
                            </span>
                        </div>

                        <textarea
                            v-if="activeCodeTab === 'html'"
                            v-model="form.html_content"
                            rows="16"
                            spellcheck="false"
                            class="w-full p-3.5 rounded-xl font-mono text-xs leading-relaxed bg-slate-950 text-emerald-300 border border-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500/50"
                        />
                        <textarea
                            v-else
                            v-model="form.css_content"
                            rows="16"
                            spellcheck="false"
                            class="w-full p-3.5 rounded-xl font-mono text-xs leading-relaxed bg-slate-950 text-sky-300 border border-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500/50"
                        />
                    </div>

                    <!-- Variable Cheatsheet -->
                    <div class="air-card p-5">
                        <div class="text-xs font-bold text-slate-700 dark:text-slate-200 mb-2.5">
                            Klik Variabel untuk Menyisipkan ke HTML:
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="v in TEMPLATE_VARIABLES"
                                :key="v.token"
                                type="button"
                                @click="insertVariable(v.token)"
                                :title="v.desc"
                                class="px-2 py-1 rounded-lg text-[11px] font-mono bg-slate-100 hover:bg-indigo-600 hover:text-white dark:bg-slate-800/90 dark:hover:bg-indigo-600 text-indigo-700 dark:text-indigo-300 transition-colors cursor-pointer"
                            >
                                {{ v.token }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Right: Instant Live Preview -->
                <div class="xl:col-span-5">
                    <div class="air-card p-6 space-y-4 sticky top-24">
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-2">
                                <Eye class="w-4 h-4 text-indigo-500" />
                                <h2 class="text-sm font-bold text-slate-900 dark:text-white">Live Preview Voucher</h2>
                            </div>
                            <span class="text-[11px] text-emerald-600 dark:text-emerald-400 font-semibold">
                                Real-time Render
                            </span>
                        </div>

                        <!-- Preview Controls -->
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                            <AppSelect
                                v-model="previewMode"
                                :options="previewModeOptions"
                                size="sm"
                                :menu-min-width="165"
                                trigger-class="!bg-slate-50 dark:!bg-slate-900"
                            />

                            <AppSelect
                                v-model="previewPrice"
                                :options="previewPriceOptions"
                                size="sm"
                                :menu-min-width="135"
                                trigger-class="!bg-slate-50 dark:!bg-slate-900"
                            />

                            <AppSelect
                                v-model="previewValidity"
                                :options="previewValidityOptions"
                                size="sm"
                                :menu-min-width="140"
                                trigger-class="!bg-slate-50 dark:!bg-slate-900"
                            />

                            <button
                                type="button"
                                @click="previewQr = !previewQr"
                                :class="[
                                    'inline-flex items-center justify-center gap-1 px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer',
                                    previewQr
                                        ? 'bg-emerald-500/15 border-emerald-500/30 text-emerald-600 dark:text-emerald-400'
                                        : 'bg-slate-100 dark:bg-slate-800 border-slate-200 dark:border-slate-700 text-slate-500',
                                ]"
                            >
                                <QrCode class="w-3.5 h-3.5" />
                                <span>QR: {{ previewQr ? 'ON' : 'OFF' }}</span>
                            </button>
                        </div>

                        <!-- Scoped Preview Canvas (White paper surface like real print) -->
                        <div class="rounded-xl bg-slate-200/80 dark:bg-slate-950/70 p-6 min-h-[260px] flex items-center justify-center overflow-x-auto border border-slate-300/60 dark:border-slate-800">
                            <component :is="'style'">{{ safePreviewCss }}</component>
                            <div v-html="renderedPreview" />
                        </div>

                        <p class="text-[11px] text-slate-500 dark:text-slate-400">
                            Preview memakai logo aktif &amp; branding dari menu <strong>Upload Logo</strong> (<code class="font-mono">{{ branding.hotspot_name }}</code> / <code class="font-mono">{{ branding.dns_name }}</code>).
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Duplicate / New Template Modal -->
        <AppModal
            :show="showCreateModal"
            max-width="md"
            title="Simpan Sebagai Template Baru"
            subtitle="Duplikasi desain voucher saat ini sebagai template baru"
            icon-bg="bg-[#562FD6]/12 text-[#562FD6] dark:text-[#A78BFA]"
            @close="showCreateModal = false"
        >
            <template #icon>
                <Code2 class="w-5 h-5" />
            </template>

            <form id="create-template-form" class="space-y-4" @submit.prevent="submitCreate">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                        Nama Template Baru <span class="text-rose-500">*</span>
                    </label>
                    <input
                        v-model="createForm.name"
                        type="text"
                        required
                        placeholder="Contoh: Voucher Promo 5K"
                        class="w-full px-3.5 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-white dark:bg-[#1a2238] text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                    />
                </div>

                <label class="flex items-center gap-2.5 px-3.5 py-3 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-[#0e1427] text-xs font-medium text-slate-700 dark:text-slate-300 cursor-pointer select-none">
                    <input v-model="createForm.is_default" type="checkbox" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-[#562FD6]" />
                    <span>Jadikan template default cetak</span>
                </label>
            </form>

            <template #footer>
                <div class="grid grid-cols-2 sm:flex sm:items-center sm:justify-end gap-2.5">
                    <button
                        type="button"
                        @click="showCreateModal = false"
                        class="px-4 py-2.5 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/80 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 transition-colors cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        form="create-template-form"
                        :disabled="createForm.processing"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] text-white shadow-md shadow-[#562FD6]/25 disabled:opacity-60 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="createForm.processing" class="w-4 h-4 animate-spin" />
                        <span>Buat Template</span>
                    </button>
                </div>
            </template>
        </AppModal>
    </AppLayout>
</template>
