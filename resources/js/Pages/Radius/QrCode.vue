<script setup>
import { computed, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import { Check, Copy, Download, Printer, QrCode, Wifi } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppSelect from '../../Components/AppSelect.vue';
import { buildHotspotLoginUrl, generateQrDataUrl, generateQrSvg } from '../../Utils/voucherRenderer';
import { useToast } from '../../Composables/useToast';

const toast = useToast();

const props = defineProps({
    branding: {
        type: Object,
        default: () => ({
            hotspot_name: 'HANS NETWORK',
            dns_name: 'hansnetwork.net',
            wifi_ssid: 'HANS NETWORK',
        }),
    },
    logoUrl: { type: String, default: '' },
    recentVouchers: { type: Array, default: () => [] },
});

const mode = ref('hotspot'); // 'hotspot' | 'wifi'
const dnsName = ref(props.branding.dns_name || 'hansnetwork.net');
const username = ref(props.recentVouchers[0]?.username || 'DEMO123');
const password = ref(props.recentVouchers[0]?.password || 'DEMO123');
const selectedVoucherId = ref(props.recentVouchers[0]?.id || '');

// Wi-Fi QR mode
const wifiSsid = ref(props.branding.wifi_ssid || props.branding.hotspot_name || 'HANS NETWORK');
const wifiPassword = ref('');
const wifiSecurity = ref('nopass'); // 'nopass' | 'WPA' | 'WEP'

const qrDataUrl = ref('');
const qrSvg = ref('');
const copied = ref(false);

watch(selectedVoucherId, (id) => {
    const v = props.recentVouchers.find((item) => Number(item.id) === Number(id));
    if (!v) return;
    username.value = v.username;
    password.value = v.password;
});

const payloadString = computed(() => {
    if (mode.value === 'wifi') {
        const escapeWifi = (s) => String(s || '').replace(/([\\;,:"])/g, '\\$1');
        const passPart = wifiSecurity.value === 'nopass' ? '' : `P:${escapeWifi(wifiPassword.value)};`;
        return `WIFI:T:${wifiSecurity.value};S:${escapeWifi(wifiSsid.value)};${passPart};`;
    }

    return buildHotspotLoginUrl(dnsName.value, username.value, password.value);
});

const refreshQr = async () => {
    qrDataUrl.value = await generateQrDataUrl(payloadString.value, 360);
    qrSvg.value = await generateQrSvg(payloadString.value);
};

watch(payloadString, () => {
    refreshQr();
}, { immediate: true });

const downloadPng = () => {
    if (!qrDataUrl.value) return;
    const link = document.createElement('a');
    link.href = qrDataUrl.value;
    link.download = mode.value === 'wifi'
        ? `qr-wifi-${wifiSsid.value || 'hotspot'}.png`
        : `qr-login-${username.value || 'voucher'}.png`;
    link.click();
};

const downloadSvg = () => {
    if (!qrSvg.value) return;
    const blob = new Blob([qrSvg.value], { type: 'image/svg+xml' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = mode.value === 'wifi'
        ? `qr-wifi-${wifiSsid.value || 'hotspot'}.svg`
        : `qr-login-${username.value || 'voucher'}.svg`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};

const copyPayload = async () => {
    try {
        await navigator.clipboard.writeText(payloadString.value);
        copied.value = true;
        toast.success('Payload QR Code berhasil disalin.');
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        toast.error('Gagal menyalin payload QR.');
    }
};

const printPoster = () => {
    window.print();
};

const voucherOptions = computed(() => [
    { value: '', label: 'Input manual...', description: 'Ketik username & password sendiri' },
    ...props.recentVouchers.map((v) => ({
        value: v.id,
        label: v.username,
        badge: v.validity || '-',
        description: `Profile: ${v.profile}`,
    })),
]);

const wifiSecurityOptions = [
    { value: 'nopass', label: 'Open / Tanpa Password', description: 'Cocok untuk Wi-Fi Hotspot publik' },
    { value: 'WPA', label: 'WPA / WPA2 / WPA3', description: 'Keamanan standar router modern' },
    { value: 'WEP', label: 'WEP', description: 'Keamanan legacy' },
];
</script>

<template>
    <Head title="QR Code Login &amp; Wi-Fi" />

    <AppLayout title="QR Code Auto-Login &amp; Wi-Fi">
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
            <!-- Left: Configuration -->
            <div class="xl:col-span-6 space-y-5 print:hidden">
                <div class="air-card p-6 space-y-4">
                    <div class="inline-flex rounded-xl bg-slate-100 dark:bg-slate-900 p-1 border border-slate-200/70 dark:border-slate-800">
                        <button
                            type="button"
                            @click="mode = 'hotspot'"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold cursor-pointer',
                                mode === 'hotspot'
                                    ? 'bg-white dark:bg-indigo-600 text-slate-900 dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400',
                            ]"
                        >
                            <QrCode class="w-3.5 h-3.5" />
                            <span>Auto-Login Hotspot</span>
                        </button>
                        <button
                            type="button"
                            @click="mode = 'wifi'"
                            :class="[
                                'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold cursor-pointer',
                                mode === 'wifi'
                                    ? 'bg-white dark:bg-indigo-600 text-slate-900 dark:text-white shadow-xs'
                                    : 'text-slate-500 dark:text-slate-400',
                            ]"
                        >
                            <Wifi class="w-3.5 h-3.5" />
                            <span>Koneksi Wi-Fi SSID</span>
                        </button>
                    </div>

                    <!-- Hotspot Auto-Login Form -->
                    <div v-if="mode === 'hotspot'" class="space-y-3.5">
                        <div v-if="recentVouchers.length > 0">
                            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                Pilih dari Voucher Tersimpan (Opsional)
                            </label>
                            <AppSelect
                                v-model="selectedVoucherId"
                                :options="voucherOptions"
                                placeholder="Input manual..."
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">DNS Login MikroTik</label>
                            <input
                                v-model="dnsName"
                                type="text"
                                class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white"
                            />
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Username / Kode Voucher</label>
                                <input
                                    v-model="username"
                                    type="text"
                                    class="w-full px-3 py-2 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Password</label>
                                <input
                                    v-model="password"
                                    type="text"
                                    class="w-full px-3 py-2 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white"
                                />
                            </div>
                        </div>
                    </div>

                    <!-- Wi-Fi SSID Form -->
                    <div v-else class="space-y-3.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nama Wi-Fi (SSID)</label>
                            <input
                                v-model="wifiSsid"
                                type="text"
                                class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white"
                            />
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">Keamanan Wi-Fi</label>
                                <AppSelect
                                    v-model="wifiSecurity"
                                    :options="wifiSecurityOptions"
                                />
                            </div>
                            <div v-if="wifiSecurity !== 'nopass'">
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Password Wi-Fi</label>
                                <input
                                    v-model="wifiPassword"
                                    type="text"
                                    class="w-full px-3 py-2 rounded-xl text-sm border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-white"
                                />
                            </div>
                        </div>
                    </div>

                    <!-- Generated Payload Box -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400">Isi QR Payload</span>
                            <button
                                type="button"
                                @click="copyPayload"
                                class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer"
                            >
                                <Check v-if="copied" class="w-3.5 h-3.5" />
                                <Copy v-else class="w-3.5 h-3.5" />
                                {{ copied ? 'Tersalin' : 'Salin' }}
                            </button>
                        </div>
                        <div class="p-3 rounded-xl font-mono text-xs bg-slate-100 dark:bg-slate-900 text-slate-700 dark:text-slate-300 break-all border border-slate-200 dark:border-slate-800">
                            {{ payloadString }}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right: Printable QR Poster Preview -->
            <div class="xl:col-span-6">
                <div class="air-card p-6 flex flex-col items-center">
                    <div class="w-full max-w-sm rounded-2xl border-2 border-slate-900 bg-white text-slate-900 p-6 text-center shadow-sm">
                        <img
                            v-if="logoUrl"
                            :src="logoUrl"
                            alt="Logo"
                            class="h-10 mx-auto mb-2 object-contain"
                        />
                        <div class="text-base font-extrabold tracking-tight uppercase">
                            {{ branding.hotspot_name }}
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            {{ mode === 'wifi' ? 'Scan untuk terhubung ke Wi-Fi' : 'Scan untuk langsung login Hotspot' }}
                        </div>

                        <div class="my-4 flex justify-center">
                            <img
                                v-if="qrDataUrl"
                                :src="qrDataUrl"
                                alt="QR Code"
                                class="w-56 h-56 border border-slate-200 rounded-xl p-2"
                            />
                        </div>

                        <div v-if="mode === 'hotspot'" class="space-y-0.5">
                            <div class="text-xs text-slate-500">Kode Voucher / Username</div>
                            <div class="font-mono text-lg font-extrabold tracking-wider">{{ username || '-' }}</div>
                            <div class="text-[11px] text-slate-500">Login: http://{{ dnsName }}</div>
                        </div>
                        <div v-else class="space-y-0.5">
                            <div class="text-xs text-slate-500">Nama Wi-Fi (SSID)</div>
                            <div class="font-mono text-lg font-extrabold">{{ wifiSsid || '-' }}</div>
                            <div class="text-[11px] text-slate-500">
                                {{ wifiSecurity === 'nopass' ? 'Open Network (Tanpa Password)' : `Keamanan: ${wifiSecurity}` }}
                            </div>
                        </div>
                    </div>

                    <!-- Download & Print Buttons -->
                    <div class="mt-5 flex flex-wrap items-center justify-center gap-2.5 print:hidden">
                        <button
                            type="button"
                            @click="downloadPng"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white cursor-pointer"
                        >
                            <Download class="w-3.5 h-3.5" />
                            <span>Unduh PNG</span>
                        </button>
                        <button
                            type="button"
                            @click="downloadSvg"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                        >
                            <Download class="w-3.5 h-3.5" />
                            <span>Unduh SVG</span>
                        </button>
                        <button
                            type="button"
                            @click="printPoster"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-emerald-600 hover:bg-emerald-500 text-white cursor-pointer"
                        >
                            <Printer class="w-3.5 h-3.5" />
                            <span>Cetak Poster QR</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
