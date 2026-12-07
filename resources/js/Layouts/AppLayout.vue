<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Archive,
    FileCode2,
    Globe,
    History,
    Image,
    Layers,
    LayoutDashboard,
    LogOut,
    Menu,
    Moon,
    QrCode,
    Radio,
    Send,
    Server,
    Sparkles,
    Sun,
    Users,
    Wifi,
    X,
} from 'lucide-vue-next';
import { useTheme } from '../Composables/useTheme';
import { useToast } from '../Composables/useToast';
import { useConfirm } from '../Composables/useConfirm';
import ConfirmModal from '../Components/ConfirmModal.vue';
import ToastContainer from '../Components/ToastContainer.vue';

defineProps({
    title: {
        type: String,
        default: 'Dashboard',
    },
});

const page = usePage();
const { isDark, toggleTheme } = useTheme();
const toast = useToast();
const { confirm } = useConfirm();
const sidebarOpen = ref(false);
const sidebarNavRef = ref(null);
const SIDEBAR_SCROLL_KEY = 'radiusops_sidebar_scroll_top';

const saveSidebarScroll = () => {
    if (!sidebarNavRef.value) return;
    try {
        sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(sidebarNavRef.value.scrollTop));
    } catch {
        // Ignore storage errors
    }
};

const syncSidebarScroll = () => {
    nextTick(() => {
        const nav = sidebarNavRef.value;
        if (!nav) return;

        // 1. Restore saved scroll position immediately (no jump to top)
        try {
            const saved = Number(sessionStorage.getItem(SIDEBAR_SCROLL_KEY));
            if (Number.isFinite(saved) && saved > 0) {
                nav.scrollTop = saved;
            }
        } catch {
            // Ignore
        }

        // 2. Ensure the active menu item is fully visible with breathing room (never clipped behind bottom card)
        const activeEl = nav.querySelector('.air-nav-active');
        if (activeEl) {
            const navRect = nav.getBoundingClientRect();
            const elRect = activeEl.getBoundingClientRect();
            const pad = 44;

            if (elRect.bottom > navRect.bottom - pad) {
                nav.scrollTop += elRect.bottom - (navRect.bottom - pad);
            } else if (elRect.top < navRect.top + pad) {
                nav.scrollTop -= navRect.top + pad - elRect.top;
            }
            saveSidebarScroll();
        }
    });
};

onMounted(() => {
    syncSidebarScroll();
});

const user = computed(() => page.props.auth?.user || null);
const currentUrl = computed(() => page.url || '');

const userInitials = computed(() => {
    const name = user.value?.name || 'AD';
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
    return name.slice(0, 2).toUpperCase();
});

watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
        if (flash?.warning) toast.warning(flash.warning);
    },
    { immediate: true, deep: true }
);

const logout = async () => {
    const ok = await confirm({
        title: 'Keluar dari Sesi?',
        message: 'Anda akan keluar dari panel RadiusOps dan perlu login kembali untuk mengakses dashboard.',
        confirmText: 'Ya, Logout',
        cancelText: 'Tetap Masuk',
        variant: 'primary',
    });
    if (ok) {
        router.post('/logout');
    }
};

const navGroups = [
    {
        label: 'Manage',
        items: [
            { label: 'Dashboard', href: '/dashboard', icon: LayoutDashboard },
            { label: 'Router & NAS', href: '/radius/nas', icon: Server },
            { label: 'VPN Hub CHR', href: '/radius/vpn', icon: Globe },
            { label: 'Profiles', href: '/radius/profiles', icon: Layers },
            { label: 'Users Hotspot', href: '/radius/users', icon: Users },
            { label: 'Users PPPoE', href: '/radius/pppoe-users', icon: Radio },
            { label: 'Sesi Aktif', href: '/radius/sessions', icon: Wifi },
        ],
    },
    {
        label: 'Hotspot Tools',
        items: [
            { label: 'Status Pelanggan', href: '/radius/status', icon: Activity },
            { label: 'Template Editor', href: '/radius/templates', icon: FileCode2 },
            { label: 'Upload Logo', href: '/radius/logos', icon: Image },
            { label: 'QR Code Login', href: '/radius/qr', icon: QrCode },
            { label: 'Backup & Restore', href: '/radius/backup', icon: Archive },
            { label: 'Changelog & Update', href: '/radius/updates', icon: History },
        ],
    },
];

watch(
    () => page.url,
    () => {
        syncSidebarScroll();
    }
);

const isLinkActive = (href) => {
    if (href === '/radius/users') {
        return currentUrl.value.startsWith('/radius/users') || currentUrl.value.startsWith('/radius/vouchers');
    }
    return currentUrl.value === href || currentUrl.value.startsWith(`${href}/`) || currentUrl.value.startsWith(`${href}?`);
};
</script>

<template>
    <div class="min-h-screen flex bg-[#F6F7FB] text-[#1B1642] dark:bg-[#0E1124] dark:text-slate-100 transition-colors duration-200">
        <!-- Mobile backdrop -->
        <div
            v-if="sidebarOpen"
            class="fixed inset-0 z-40 bg-[#181038]/55 backdrop-blur-xs lg:hidden"
            @click="sidebarOpen = false"
        />

        <!-- Signature Airnow Royal-Purple Floating Sidebar -->
        <aside
            :class="[
                'print:hidden fixed inset-y-0 left-0 z-50 w-64 flex flex-col text-white transition-transform duration-200',
                'bg-gradient-to-b from-[#4C25BA] via-[#4521AC] to-[#361691] shadow-[0_20px_50px_-15px_rgba(55,23,148,0.45)]',
                'lg:sticky lg:top-3.5 lg:ml-3.5 lg:my-3.5 lg:h-[calc(100vh-1.75rem)] lg:rounded-[28px] lg:translate-x-0',
                sidebarOpen ? 'translate-x-0' : '-translate-x-full',
            ]"
        >
            <!-- Brand Header -->
            <div class="h-16 px-5 flex items-center justify-between shrink-0">
                <Link href="/dashboard" class="flex items-center gap-3 group">
                    <div class="w-9 h-9 rounded-xl bg-white/15 backdrop-blur-xs flex items-center justify-center ring-1 ring-white/20">
                        <Send class="w-4 h-4 text-[#14C3D6] -rotate-12 fill-[#14C3D6]/20" />
                    </div>
                    <div class="leading-tight">
                        <div class="font-extrabold tracking-tight text-lg text-white">
                            RadiusOps
                        </div>
                        <div class="text-[10px] font-medium text-indigo-200/75 tracking-wide">
                            FreeRADIUS Suite
                        </div>
                    </div>
                </Link>
                <button
                    type="button"
                    class="lg:hidden p-1.5 rounded-xl text-indigo-200 hover:bg-white/10 cursor-pointer"
                    @click="sidebarOpen = false"
                >
                    <X class="w-5 h-5" />
                </button>
            </div>

            <!-- Navigation with Airnow Curved-Out Active Pill (preserves scroll & keeps active item visible) -->
            <nav
                ref="sidebarNavRef"
                @scroll.passive="saveSidebarScroll"
                class="no-scrollbar flex-1 overflow-y-auto overflow-x-hidden px-3.5 lg:pl-4 lg:pr-0 py-1.5 space-y-4"
            >
                <div v-for="group in navGroups" :key="group.label">
                    <p class="px-3 mb-1.5 text-[10px] font-bold uppercase tracking-[0.14em] text-indigo-200/60">
                        {{ group.label }}
                    </p>
                    <div class="space-y-0.5">
                        <Link
                            v-for="item in group.items"
                            :key="item.href"
                            :href="item.href"
                            prefetch
                            cache-for="30s"
                            @click="saveSidebarScroll(); sidebarOpen = false"
                            :class="[
                                'group flex items-center gap-3 px-4 py-2 text-[13px] transition-all',
                                isLinkActive(item.href)
                                    ? 'air-nav-active font-bold'
                                    : 'text-indigo-100/80 hover:text-white hover:bg-white/10 rounded-full lg:rounded-r-none lg:rounded-l-full font-medium',
                            ]"
                        >
                            <component
                                :is="item.icon"
                                :class="[
                                    'w-4 h-4 shrink-0 transition-colors',
                                    isLinkActive(item.href)
                                        ? 'text-[#14C3D6]'
                                        : 'text-indigo-200/75 group-hover:text-white',
                                ]"
                            />
                            <span class="truncate">{{ item.label }}</span>
                        </Link>
                    </div>
                </div>
            </nav>

            <!-- Airnow-style Bottom Quick Card -->
            <div class="p-3.5 shrink-0">
                <div class="relative overflow-hidden rounded-2xl bg-white/10 border border-white/15 p-3.5 backdrop-blur-xs">
                    <div class="absolute -right-6 -bottom-6 w-20 h-20 rounded-full bg-[#14C3D6]/25 blur-xl pointer-events-none" />
                    <div class="relative z-10">
                        <div class="flex items-center gap-1.5 text-xs font-bold text-white">
                            <Sparkles class="w-3.5 h-3.5 text-[#14C3D6]" />
                            <span>Integrasi Login</span>
                        </div>
                        <p class="text-[11px] text-indigo-100/75 mt-1 leading-relaxed">
                            Pasang script status &amp; QR ke MikroTik Anda.
                        </p>
                        <Link
                            href="/radius/status"
                            @click="sidebarOpen = false"
                            class="mt-3 inline-flex items-center justify-center px-4 py-1.5 rounded-xl text-[11px] font-bold bg-[#14C3D6] hover:bg-[#10B2C4] text-white shadow-md shadow-[#14C3D6]/25 transition-colors"
                        >
                            Buka Panduan
                        </Link>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Main Column -->
        <div class="flex-1 flex flex-col min-w-0">
            <!-- Airy Clean Topbar -->
            <header class="print:hidden sticky top-0 z-30 h-20 px-4 sm:px-8 flex items-center justify-between bg-[#F6F7FB]/90 dark:bg-[#0E1124]/90 backdrop-blur-md">
                <div class="flex items-center gap-3 min-w-0">
                    <button
                        type="button"
                        class="lg:hidden p-2 rounded-xl bg-white dark:bg-[#161B33] text-[#4A24B7] dark:text-slate-200 shadow-xs border border-slate-100 dark:border-slate-800 cursor-pointer"
                        @click="sidebarOpen = true"
                    >
                        <Menu class="w-5 h-5" />
                    </button>
                    <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight text-[#1B1642] dark:text-white truncate">
                        {{ title }}
                    </h1>
                </div>

                <div class="flex items-center gap-2.5">
                    <!-- Theme Switch -->
                    <button
                        type="button"
                        @click="toggleTheme"
                        class="w-10 h-10 rounded-2xl flex items-center justify-center bg-white dark:bg-[#161B33] border border-slate-100 dark:border-slate-800 shadow-xs text-slate-600 dark:text-slate-300 hover:border-[#4A24B7]/30 transition-all cursor-pointer"
                        :title="isDark ? 'Beralih ke Light Mode' : 'Beralih ke Dark Mode'"
                    >
                        <Sun v-if="isDark" class="w-4 h-4 text-amber-400" />
                        <Moon v-else class="w-4 h-4 text-[#4A24B7]" />
                    </button>

                    <!-- Avatar Pill -> /profile -->
                    <Link
                        v-if="user"
                        href="/profile"
                        :class="[
                            'flex items-center gap-2.5 pl-1.5 pr-3.5 py-1.5 rounded-2xl bg-white dark:bg-[#161B33] border shadow-xs transition-all',
                            currentUrl.startsWith('/profile')
                                ? 'border-[#4A24B7] ring-2 ring-[#4A24B7]/15'
                                : 'border-slate-100 dark:border-slate-800 hover:border-[#4A24B7]/30',
                        ]"
                        title="Profil Akun Admin"
                    >
                        <div class="w-7 h-7 rounded-xl bg-gradient-to-br from-[#562FD6] to-[#14C3D6] text-white flex items-center justify-center font-bold text-[11px] uppercase">
                            {{ userInitials }}
                        </div>
                        <div class="hidden sm:block text-left leading-tight">
                            <div class="text-xs font-bold text-[#1B1642] dark:text-white max-w-[110px] truncate">{{ user.name }}</div>
                            <div class="text-[10px] text-slate-400">@{{ user.username }}</div>
                        </div>
                    </Link>

                    <!-- Logout Icon Button -->
                    <button
                        v-if="user"
                        type="button"
                        @click="logout"
                        class="w-10 h-10 rounded-2xl flex items-center justify-center bg-white dark:bg-[#161B33] border border-slate-100 dark:border-slate-800 shadow-xs text-rose-500 hover:bg-rose-50 dark:hover:bg-rose-950/50 transition-all cursor-pointer"
                        title="Logout"
                    >
                        <LogOut class="w-4 h-4" />
                    </button>
                </div>
            </header>

            <!-- Subtle divider matching Airnow -->
            <div class="print:hidden px-4 sm:px-8">
                <div class="h-px bg-slate-200/70 dark:bg-slate-800/80" />
            </div>

            <!-- Page Content -->
            <main class="flex-1 p-4 sm:p-8 max-w-[1560px] w-full mx-auto">
                <slot />
            </main>
        </div>

        <!-- Global Custom Confirm Modal & Animated Toast Alerts -->
        <ConfirmModal />
        <ToastContainer />
    </div>
</template>
