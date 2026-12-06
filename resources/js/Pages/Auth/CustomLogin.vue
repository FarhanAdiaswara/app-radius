<script setup>
import { ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertCircle,
    Eye,
    EyeOff,
    Loader2,
    Lock,
    Moon,
    Send,
    ShieldCheck,
    Sun,
    User,
} from 'lucide-vue-next';
import { useTheme } from '../../Composables/useTheme';
import { useToast } from '../../Composables/useToast';
import ToastContainer from '../../Components/ToastContainer.vue';

const page = usePage();
const { isDark, toggleTheme } = useTheme();
const toast = useToast();
const showPassword = ref(false);

const form = useForm({
    login: '',
    password: '',
    remember: true,
});

watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    },
    { immediate: true, deep: true }
);

const submit = () => {
    form.post('/login', {
        onFinish: () => {
            form.reset('password');
        },
    });
};
</script>

<template>
    <Head title="Login" />

    <div class="min-h-screen relative flex items-center justify-center p-4 bg-[#F6F7FB] dark:bg-[#0E1124] transition-colors duration-200 overflow-hidden">
        <!-- Ambient Airnow accents -->
        <div class="pointer-events-none absolute -top-36 -left-36 w-[420px] h-[420px] rounded-full bg-[#562FD6]/15 blur-3xl" />
        <div class="pointer-events-none absolute -bottom-36 -right-36 w-[420px] h-[420px] rounded-full bg-[#14C3D6]/18 blur-3xl" />

        <!-- Theme Toggle -->
        <button
            type="button"
            @click="toggleTheme"
            class="fixed top-5 right-5 z-20 w-10 h-10 rounded-2xl flex items-center justify-center border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#161B33] text-slate-700 dark:text-slate-200 shadow-sm hover:border-[#4A24B7]/40 transition-all cursor-pointer"
            :title="isDark ? 'Light Mode' : 'Dark Mode'"
        >
            <Sun v-if="isDark" class="w-4 h-4 text-amber-400" />
            <Moon v-else class="w-4 h-4 text-[#4A24B7]" />
        </button>

        <!-- Airnow Split Login Card -->
        <div class="relative z-10 w-full max-w-4xl grid grid-cols-1 md:grid-cols-12 rounded-[32px] overflow-hidden bg-white dark:bg-[#161B33] border border-slate-100 dark:border-slate-800 shadow-[0_24px_70px_-18px_rgba(45,24,132,0.22)]">
            <!-- Left Royal Purple Brand Panel -->
            <div class="md:col-span-5 relative p-8 sm:p-10 bg-gradient-to-b from-[#4C25BA] via-[#431FA6] to-[#34148C] text-white flex flex-col justify-between overflow-hidden">
                <div class="absolute -right-14 -bottom-14 w-56 h-56 rounded-full bg-[#14C3D6]/25 blur-2xl pointer-events-none" />
                <div class="relative z-10">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-2xl bg-white/15 backdrop-blur-xs flex items-center justify-center ring-1 ring-white/20">
                            <Send class="w-5 h-5 text-[#14C3D6] -rotate-12 fill-[#14C3D6]/20" />
                        </div>
                        <span class="text-xl font-extrabold tracking-tight">RadiusOps</span>
                    </div>

                    <h2 class="mt-8 text-2xl font-extrabold leading-snug">
                        Kelola FreeRADIUS &amp; MikroTik dalam satu panel modern.
                    </h2>
                    <p class="mt-3 text-xs leading-relaxed text-indigo-100/80">
                        Multi-Router NAS, Profil Hotspot &amp; PPPoE, cetak voucher 25/A4, QR auto-login, hingga monitoring sesi aktif secara realtime.
                    </p>
                </div>

                <div class="relative z-10 mt-8 pt-6 border-t border-white/15 flex items-center gap-2 text-[11px] text-indigo-100/85">
                    <ShieldCheck class="w-4 h-4 text-[#14C3D6] shrink-0" />
                    <span>Autentikasi aktif terverifikasi di database utama</span>
                </div>
            </div>

            <!-- Right Login Form -->
            <div class="md:col-span-7 p-8 sm:p-10 flex flex-col justify-center">
                <div class="mb-7">
                    <h1 class="text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white">
                        Selamat Datang
                    </h1>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        Masuk menggunakan <strong class="text-[#1B1642] dark:text-slate-200">Email</strong> atau <strong class="text-[#1B1642] dark:text-slate-200">Username</strong> aktif Anda.
                    </p>
                </div>

                <div
                    v-if="form.errors.login || form.errors.password"
                    class="mb-5 flex items-start gap-2.5 rounded-2xl border border-rose-200 dark:border-rose-800/80 bg-rose-50 dark:bg-rose-950/60 px-4 py-3 text-xs font-medium text-rose-700 dark:text-rose-300"
                >
                    <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" />
                    <span>{{ form.errors.login || form.errors.password }}</span>
                </div>

                <form class="space-y-4" @submit.prevent="submit">
                    <div>
                        <label for="login" class="block text-xs font-bold text-slate-600 dark:text-slate-300 mb-1.5">
                            Email atau Username
                        </label>
                        <div class="relative">
                            <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                id="login"
                                v-model="form.login"
                                type="text"
                                autocomplete="username"
                                required
                                autofocus
                                placeholder="admin atau admin@radius.local"
                                class="w-full pl-10 pr-4 py-3 rounded-2xl text-sm border bg-[#F6F7FB] dark:bg-[#0E1124] border-slate-200/80 dark:border-slate-700/90 text-[#1B1642] dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#562FD6]/35 focus:border-[#562FD6] transition-all"
                            />
                        </div>
                    </div>

                    <div>
                        <label for="password" class="block text-xs font-bold text-slate-600 dark:text-slate-300 mb-1.5">
                            Password
                        </label>
                        <div class="relative">
                            <Lock class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                id="password"
                                v-model="form.password"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="current-password"
                                required
                                placeholder="Masukkan password"
                                class="w-full pl-10 pr-11 py-3 rounded-2xl text-sm border bg-[#F6F7FB] dark:bg-[#0E1124] border-slate-200/80 dark:border-slate-700/90 text-[#1B1642] dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#562FD6]/35 focus:border-[#562FD6] transition-all"
                            />
                            <button
                                type="button"
                                class="absolute right-3.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                @click="showPassword = !showPassword"
                            >
                                <EyeOff v-if="showPassword" class="w-4 h-4" />
                                <Eye v-else class="w-4 h-4" />
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center justify-between pt-1">
                        <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer select-none">
                            <input
                                v-model="form.remember"
                                type="checkbox"
                                class="w-4 h-4 rounded border-slate-300 dark:border-slate-700 text-[#562FD6] focus:ring-[#562FD6]/40"
                            />
                            <span>Ingat sesi saya</span>
                        </label>
                    </div>

                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="w-full mt-2 inline-flex items-center justify-center gap-2 py-3 px-4 rounded-2xl text-sm font-bold text-white bg-gradient-to-r from-[#562FD6] to-[#411FA8] hover:from-[#4A25B5] hover:to-[#35178E] disabled:opacity-60 shadow-xl shadow-[#562FD6]/30 transition-all cursor-pointer"
                    >
                        <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
                        <span>{{ form.processing ? 'Memverifikasi...' : 'Masuk ke Dashboard' }}</span>
                    </button>
                </form>
            </div>
        </div>

        <ToastContainer />
    </div>
</template>
