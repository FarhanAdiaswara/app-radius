<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import {
    AtSign,
    Calendar,
    Check,
    CheckCircle2,
    Clock,
    Eye,
    EyeOff,
    KeyRound,
    Loader2,
    Lock,
    Mail,
    RotateCcw,
    Save,
    Shield,
    ShieldCheck,
    Sparkles,
    User,
    XCircle,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    account: {
        type: Object,
        required: true,
    },
});

const activeTab = ref('profile'); // 'profile' | 'security'
const showCurrentPw = ref(false);
const showNewPw = ref(false);
const showConfirmPw = ref(false);

const profileForm = useForm({
    name: props.account.name || '',
    username: props.account.username || '',
    email: props.account.email || '',
});

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const hasProfileChanges = computed(() =>
    profileForm.name !== (props.account.name || '') ||
    profileForm.username !== (props.account.username || '') ||
    profileForm.email !== (props.account.email || '')
);

const initials = computed(() => {
    const parts = (profileForm.name || props.account.name || 'AD').trim().split(/\s+/);
    if (parts.length >= 2) {
        return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
    }
    return (parts[0] || 'AD').slice(0, 2).toUpperCase();
});

// Live password strength calculation
const passwordScore = computed(() => {
    const pw = passwordForm.password || '';
    if (!pw) return 0;
    let score = 0;
    if (pw.length >= 6) score += 1;
    if (pw.length >= 10) score += 1;
    if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) score += 1;
    if (/\d/.test(pw) && /[^A-Za-z0-9]/.test(pw)) score += 1;
    else if (/\d/.test(pw) && pw.length >= 8) score += 1;
    return Math.min(4, score);
});

const passwordStrengthMeta = computed(() => {
    const score = passwordScore.value;
    if (score === 0) return { label: '', color: 'bg-slate-200 dark:bg-slate-800', text: 'text-slate-400' };
    if (score === 1) return { label: 'Lemah', color: 'bg-rose-500', text: 'text-rose-500' };
    if (score === 2) return { label: 'Cukup', color: 'bg-amber-500', text: 'text-amber-500' };
    if (score === 3) return { label: 'Baik', color: 'bg-cyan-500', text: 'text-cyan-500' };
    return { label: 'Sangat Kuat', color: 'bg-emerald-500', text: 'text-emerald-500' };
});

const passwordMatches = computed(() => {
    if (!passwordForm.password_confirmation) return null;
    return passwordForm.password === passwordForm.password_confirmation;
});

const resetProfileForm = () => {
    profileForm.name = props.account.name || '';
    profileForm.username = props.account.username || '';
    profileForm.email = props.account.email || '';
    profileForm.clearErrors();
};

const submitProfile = () => {
    profileForm.put('/profile', {
        preserveScroll: true,
    });
};

const submitPassword = () => {
    passwordForm.put('/profile/password', {
        preserveScroll: true,
        onSuccess: () => {
            passwordForm.reset();
        },
    });
};

const formatDateTime = (iso) => {
    if (!iso) return '-';
    try {
        return new Date(iso).toLocaleString('id-ID', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return iso;
    }
};

const formatDate = (iso) => {
    if (!iso) return '-';
    try {
        return new Date(iso).toLocaleDateString('id-ID', {
            day: '2-digit',
            month: 'long',
            year: 'numeric',
        });
    } catch {
        return iso;
    }
};
</script>

<template>
    <Head title="Profil Akun Admin" />

    <AppLayout title="Profil Akun">
        <div class="max-w-5xl mx-auto space-y-6">
            <!-- Premium Gradient Hero Profile Card -->
            <div class="rounded-3xl border border-slate-200/90 dark:border-slate-800 bg-white dark:bg-[#11182d] overflow-hidden shadow-sm">
                <!-- Ambient Gradient Banner (Airnow Purple -> Cyan) -->
                <div class="relative h-28 sm:h-32 bg-gradient-to-r from-[#4C25BA] via-[#562FD6] to-[#14C3D6] overflow-hidden">
                    <div class="absolute -top-12 -right-12 w-56 h-56 rounded-full bg-white/15 blur-2xl" />
                    <div class="absolute -bottom-16 left-1/3 w-64 h-64 rounded-full bg-indigo-950/25 blur-2xl" />
                    <div
                        class="absolute inset-0 opacity-15"
                        style="background-image: radial-gradient(circle at 1px 1px, #ffffff 1px, transparent 0); background-size: 20px 20px;"
                    />
                    <div class="relative z-10 h-full px-6 flex items-start justify-end pt-4">
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-semibold bg-white/15 text-white backdrop-blur-md border border-white/20">
                            <Sparkles class="w-3 h-3" />
                            RadiusOps Administrator
                        </span>
                    </div>
                </div>

                <!-- Profile Identity Row (clean on both mobile & desktop — never collides with banner) -->
                <div class="px-5 sm:px-6 pb-6">
                    <div class="flex items-end justify-between gap-4 -mt-10 relative z-10">
                        <!-- Overlapping Avatar -->
                        <div class="relative shrink-0">
                            <div class="w-20 h-20 rounded-2xl bg-gradient-to-br from-[#562FD6] to-[#14C3D6] text-white flex items-center justify-center font-extrabold text-2xl tracking-tight shadow-xl shadow-[#562FD6]/25 ring-4 ring-white dark:ring-[#161B33]">
                                {{ initials }}
                            </div>
                            <span
                                v-if="account.is_active"
                                class="absolute -bottom-1 -right-1 w-5 h-5 rounded-full bg-emerald-500 ring-4 ring-white dark:ring-[#11182d] flex items-center justify-center"
                                title="Akun Aktif"
                            >
                                <Check class="w-3 h-3 text-white stroke-[3]" />
                            </span>
                        </div>

                        <!-- Desktop Meta Pills -->
                        <div class="hidden md:flex flex-wrap items-center gap-2 text-[11px] pb-1">
                            <div class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-900/80 border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300">
                                <Clock class="w-3.5 h-3.5 text-indigo-500" />
                                <span>Login: <strong>{{ formatDateTime(account.last_login_at) }}</strong></span>
                            </div>
                            <div class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-900/80 border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300">
                                <Calendar class="w-3.5 h-3.5 text-cyan-500" />
                                <span>Bergabung: <strong>{{ formatDate(account.created_at) }}</strong></span>
                            </div>
                        </div>
                    </div>

                    <!-- Identity Text (always cleanly inside card surface below banner) -->
                    <div class="mt-3.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-xl font-bold tracking-tight text-slate-900 dark:text-white">
                                {{ account.name }}
                            </h2>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 border border-indigo-500/20">
                                {{ account.role || 'admin' }}
                            </span>
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400 mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="inline-flex items-center gap-1 font-mono text-slate-700 dark:text-slate-300">
                                <AtSign class="w-3.5 h-3.5 text-indigo-400" />{{ account.username }}
                            </span>
                            <span class="hidden sm:inline text-slate-300 dark:text-slate-700">&bull;</span>
                            <span class="inline-flex items-center gap-1 break-all">
                                <Mail class="w-3.5 h-3.5 text-slate-400 shrink-0" />{{ account.email }}
                            </span>
                        </div>

                        <!-- Mobile Meta Pills -->
                        <div class="mt-4 flex md:hidden flex-wrap items-center gap-2 text-[11px]">
                            <div class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-900/80 border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300">
                                <Clock class="w-3.5 h-3.5 text-indigo-500 shrink-0" />
                                <span>Login: <strong>{{ formatDateTime(account.last_login_at) }}</strong></span>
                            </div>
                            <div class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-900/80 border border-slate-200/80 dark:border-slate-800 text-slate-600 dark:text-slate-300">
                                <Calendar class="w-3.5 h-3.5 text-cyan-500 shrink-0" />
                                <span>Bergabung: <strong>{{ formatDate(account.created_at) }}</strong></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Split Settings Layout -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                <!-- Left Rail: Section Navigation + Security Overview -->
                <div class="lg:col-span-4 space-y-4">
                    <div class="air-card p-2.5 space-y-1">
                        <button
                            type="button"
                            @click="activeTab = 'profile'"
                            :class="[
                                'w-full flex items-center gap-3 px-3.5 py-3 rounded-2xl text-left transition-all cursor-pointer',
                                activeTab === 'profile'
                                    ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] text-white shadow-lg shadow-[#562FD6]/25'
                                    : 'text-slate-600 dark:text-slate-300 hover:bg-[#F6F7FB] dark:hover:bg-slate-800/70',
                            ]"
                        >
                            <div
                                :class="[
                                    'w-8 h-8 rounded-lg flex items-center justify-center shrink-0',
                                    activeTab === 'profile' ? 'bg-white/20 text-white' : 'bg-indigo-500/10 text-indigo-500',
                                ]"
                            >
                                <User class="w-4 h-4" />
                            </div>
                            <div class="min-w-0">
                                <div class="text-xs font-bold leading-tight">Informasi Akun</div>
                                <div :class="['text-[11px] mt-0.5 truncate', activeTab === 'profile' ? 'text-indigo-100' : 'text-slate-400']">
                                    Nama, username &amp; email
                                </div>
                            </div>
                        </button>

                        <button
                            type="button"
                            @click="activeTab = 'security'"
                            :class="[
                                'w-full flex items-center gap-3 px-3.5 py-3 rounded-2xl text-left transition-all cursor-pointer',
                                activeTab === 'security'
                                    ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] text-white shadow-lg shadow-[#562FD6]/25'
                                    : 'text-slate-600 dark:text-slate-300 hover:bg-[#F6F7FB] dark:hover:bg-slate-800/70',
                            ]"
                        >
                            <div
                                :class="[
                                    'w-8 h-8 rounded-lg flex items-center justify-center shrink-0',
                                    activeTab === 'security' ? 'bg-white/20 text-white' : 'bg-amber-500/10 text-amber-500',
                                ]"
                            >
                                <KeyRound class="w-4 h-4" />
                            </div>
                            <div class="min-w-0">
                                <div class="text-xs font-bold leading-tight">Keamanan &amp; Password</div>
                                <div :class="['text-[11px] mt-0.5 truncate', activeTab === 'security' ? 'text-indigo-100' : 'text-slate-400']">
                                    Ganti kata sandi login
                                </div>
                            </div>
                        </button>
                    </div>

                    <!-- Security Status Card -->
                    <div class="rounded-2xl border border-slate-200/90 dark:border-slate-800 bg-white dark:bg-[#11182d] p-4 shadow-xs space-y-3">
                        <div class="flex items-center gap-2 text-xs font-bold text-slate-800 dark:text-white">
                            <Shield class="w-4 h-4 text-emerald-500" />
                            <span>Status Keamanan Akun</span>
                        </div>
                        <ul class="space-y-2 text-xs text-slate-600 dark:text-slate-400">
                            <li class="flex items-center gap-2">
                                <CheckCircle2 class="w-3.5 h-3.5 text-emerald-500 shrink-0" />
                                <span>Login fleksibel via Username / Email</span>
                            </li>
                            <li class="flex items-center gap-2">
                                <CheckCircle2 class="w-3.5 h-3.5 text-emerald-500 shrink-0" />
                                <span>Proteksi rate-limit anti brute-force</span>
                            </li>
                            <li class="flex items-center gap-2">
                                <CheckCircle2 class="w-3.5 h-3.5 text-emerald-500 shrink-0" />
                                <span>Validasi status aktif di DB utama</span>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Right Content Panel -->
                <div class="lg:col-span-8">
                    <!-- TAB 1: Profile Information -->
                    <div
                        v-if="activeTab === 'profile'"
                        class="rounded-2xl border border-slate-200/90 dark:border-slate-800 bg-white dark:bg-[#11182d] shadow-xs overflow-hidden"
                    >
                        <div class="px-6 py-4 border-b border-slate-200/80 dark:border-slate-800 flex items-center justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-bold text-slate-900 dark:text-white">Informasi Profil Admin</h3>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                    Perbarui detail identitas yang tampil di dashboard dan digunakan saat masuk.
                                </p>
                            </div>
                            <span
                                v-if="hasProfileChanges"
                                class="shrink-0 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-600 dark:text-amber-300"
                            >
                                Belum disimpan
                            </span>
                        </div>

                        <form class="p-6 space-y-5" @submit.prevent="submitProfile">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                        Nama Lengkap
                                    </label>
                                    <div class="relative">
                                        <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            v-model="profileForm.name"
                                            type="text"
                                            required
                                            placeholder="Administrator"
                                            class="w-full pl-10 pr-4 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                        />
                                    </div>
                                    <p v-if="profileForm.errors.name" class="text-xs text-rose-500 mt-1.5">{{ profileForm.errors.name }}</p>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                        Username Login
                                    </label>
                                    <div class="relative">
                                        <AtSign class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            v-model="profileForm.username"
                                            type="text"
                                            required
                                            autocomplete="username"
                                            class="w-full pl-10 pr-4 py-2.5 rounded-xl text-sm font-mono border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                        />
                                    </div>
                                    <p v-if="profileForm.errors.username" class="text-xs text-rose-500 mt-1.5">{{ profileForm.errors.username }}</p>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                        Alamat Email
                                    </label>
                                    <div class="relative">
                                        <Mail class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            v-model="profileForm.email"
                                            type="email"
                                            required
                                            autocomplete="email"
                                            class="w-full pl-10 pr-4 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                        />
                                    </div>
                                    <p v-if="profileForm.errors.email" class="text-xs text-rose-500 mt-1.5">{{ profileForm.errors.email }}</p>
                                </div>
                            </div>

                            <div class="pt-4 border-t border-slate-200/80 dark:border-slate-800 flex items-center justify-end gap-2.5">
                                <button
                                    v-if="hasProfileChanges"
                                    type="button"
                                    @click="resetProfileForm"
                                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                                >
                                    <RotateCcw class="w-3.5 h-3.5" />
                                    <span>Batalkan</span>
                                </button>
                                <button
                                    type="submit"
                                    :disabled="profileForm.processing || !hasProfileChanges"
                                    class="inline-flex items-center gap-1.5 px-5 py-2.5 rounded-xl text-xs font-semibold bg-gradient-to-r from-indigo-600 to-blue-600 hover:from-indigo-500 hover:to-blue-500 text-white disabled:opacity-50 shadow-md shadow-indigo-600/20 transition-all cursor-pointer"
                                >
                                    <Loader2 v-if="profileForm.processing" class="w-3.5 h-3.5 animate-spin" />
                                    <Save v-else class="w-3.5 h-3.5" />
                                    <span>Simpan Perubahan</span>
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- TAB 2: Security & Password -->
                    <div
                        v-else
                        class="rounded-2xl border border-slate-200/90 dark:border-slate-800 bg-white dark:bg-[#11182d] shadow-xs overflow-hidden"
                    >
                        <div class="px-6 py-4 border-b border-slate-200/80 dark:border-slate-800">
                            <h3 class="text-sm font-bold text-slate-900 dark:text-white">Ubah Password Login</h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                Pastikan password baru kuat dan berbeda dari password lama Anda.
                            </p>
                        </div>

                        <form class="p-6 space-y-5" @submit.prevent="submitPassword">
                            <div>
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                    Password Saat Ini
                                </label>
                                <div class="relative">
                                    <Lock class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                    <input
                                        v-model="passwordForm.current_password"
                                        :type="showCurrentPw ? 'text' : 'password'"
                                        required
                                        autocomplete="current-password"
                                        placeholder="Masukkan password saat ini"
                                        class="w-full pl-10 pr-10 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                    />
                                    <button
                                        type="button"
                                        @click="showCurrentPw = !showCurrentPw"
                                        class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                    >
                                        <EyeOff v-if="showCurrentPw" class="w-4 h-4" />
                                        <Eye v-else class="w-4 h-4" />
                                    </button>
                                </div>
                                <p v-if="passwordForm.errors.current_password" class="text-xs text-rose-500 mt-1.5">{{ passwordForm.errors.current_password }}</p>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                        Password Baru
                                    </label>
                                    <div class="relative">
                                        <KeyRound class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            v-model="passwordForm.password"
                                            :type="showNewPw ? 'text' : 'password'"
                                            required
                                            autocomplete="new-password"
                                            placeholder="Minimal 6 karakter"
                                            class="w-full pl-10 pr-10 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                        />
                                        <button
                                            type="button"
                                            @click="showNewPw = !showNewPw"
                                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                        >
                                            <EyeOff v-if="showNewPw" class="w-4 h-4" />
                                            <Eye v-else class="w-4 h-4" />
                                        </button>
                                    </div>
                                    <p v-if="passwordForm.errors.password" class="text-xs text-rose-500 mt-1.5">{{ passwordForm.errors.password }}</p>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1.5">
                                        Konfirmasi Password Baru
                                    </label>
                                    <div class="relative">
                                        <ShieldCheck class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            v-model="passwordForm.password_confirmation"
                                            :type="showConfirmPw ? 'text' : 'password'"
                                            required
                                            autocomplete="new-password"
                                            placeholder="Ulangi password baru"
                                            class="w-full pl-10 pr-10 py-2.5 rounded-xl text-sm border border-slate-200 dark:border-slate-700/90 bg-slate-50 dark:bg-[#172036] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/40 focus:border-indigo-500 transition-all"
                                        />
                                        <button
                                            type="button"
                                            @click="showConfirmPw = !showConfirmPw"
                                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                        >
                                            <EyeOff v-if="showConfirmPw" class="w-4 h-4" />
                                            <Eye v-else class="w-4 h-4" />
                                        </button>
                                    </div>

                                    <div v-if="passwordMatches !== null" class="mt-1.5 text-[11px] font-medium flex items-center gap-1">
                                        <CheckCircle2 v-if="passwordMatches" class="w-3.5 h-3.5 text-emerald-500" />
                                        <XCircle v-else class="w-3.5 h-3.5 text-rose-500" />
                                        <span :class="passwordMatches ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-500'">
                                            {{ passwordMatches ? 'Password cocok' : 'Konfirmasi password belum cocok' }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Live Password Strength Meter -->
                            <div v-if="passwordForm.password" class="rounded-xl bg-slate-50 dark:bg-[#0e1528] border border-slate-200/80 dark:border-slate-800 p-3.5 space-y-2">
                                <div class="flex items-center justify-between text-xs">
                                    <span class="text-slate-500 dark:text-slate-400 font-medium">Kekuatan Password</span>
                                    <span :class="['font-bold', passwordStrengthMeta.text]">{{ passwordStrengthMeta.label }}</span>
                                </div>
                                <div class="grid grid-cols-4 gap-1.5">
                                    <div
                                        v-for="bar in 4"
                                        :key="bar"
                                        :class="[
                                            'h-1.5 rounded-full transition-all duration-300',
                                            bar <= passwordScore ? passwordStrengthMeta.color : 'bg-slate-200 dark:bg-slate-800',
                                        ]"
                                    />
                                </div>
                                <p class="text-[11px] text-slate-400">
                                    Tips: Kombinasikan huruf besar, huruf kecil, angka, dan minimal 8–10 karakter.
                                </p>
                            </div>

                            <div class="pt-4 border-t border-slate-200/80 dark:border-slate-800 flex justify-end">
                                <button
                                    type="submit"
                                    :disabled="passwordForm.processing || !passwordForm.current_password || !passwordForm.password || passwordMatches === false"
                                    class="inline-flex items-center gap-1.5 px-5 py-2.5 rounded-xl text-xs font-semibold bg-gradient-to-r from-indigo-600 to-blue-600 hover:from-indigo-500 hover:to-blue-500 text-white disabled:opacity-50 shadow-md shadow-indigo-600/20 transition-all cursor-pointer"
                                >
                                    <Loader2 v-if="passwordForm.processing" class="w-3.5 h-3.5 animate-spin" />
                                    <KeyRound v-else class="w-3.5 h-3.5" />
                                    <span>Perbarui Password</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
