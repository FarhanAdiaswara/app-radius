<script>
let openModalCount = 0;
</script>

<script setup>
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    maxWidth: { type: String, default: 'lg' },
    iconBg: { type: String, default: 'bg-[#4A24B7]/10 text-[#4A24B7] dark:text-[#A78BFA]' },
    bodyClass: { type: String, default: '' },
});

const emit = defineEmits(['close']);

const maxWidthClass = computed(() => {
    const map = {
        xs: 'sm:max-w-xs',
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
    };
    return map[props.maxWidth] || 'sm:max-w-lg';
});

let locked = false;

const lockScroll = () => {
    if (locked || typeof document === 'undefined') return;
    locked = true;
    openModalCount += 1;
    document.body.style.overflow = 'hidden';
};

const unlockScroll = () => {
    if (!locked || typeof document === 'undefined') return;
    locked = false;
    openModalCount = Math.max(0, openModalCount - 1);
    if (openModalCount === 0) {
        document.body.style.overflow = '';
    }
};

watch(
    () => props.show,
    (val) => {
        if (val) lockScroll();
        else unlockScroll();
    },
    { immediate: true }
);

const onKeydown = (e) => {
    if (e.key === 'Escape' && props.show) {
        emit('close');
    }
};

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    unlockScroll();
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="show"
                class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-0 sm:p-6 bg-slate-950/65 backdrop-blur-xs"
                @click.self="emit('close')"
            >
                <div
                    role="dialog"
                    aria-modal="true"
                    :class="[
                        'w-full max-h-[92dvh] sm:max-h-[88vh] flex flex-col overflow-hidden',
                        'rounded-t-3xl sm:rounded-3xl border-t sm:border border-slate-200/90 dark:border-slate-800',
                        'bg-white dark:bg-[#131930] shadow-[0_24px_70px_-15px_rgba(15,23,42,0.5)]',
                        maxWidthClass,
                    ]"
                >
                    <!-- Mobile Sheet Handle -->
                    <div class="sm:hidden flex justify-center pt-2.5 pb-0.5 shrink-0">
                        <div class="w-10 h-1 rounded-full bg-slate-300/90 dark:bg-slate-700" />
                    </div>

                    <!-- Sticky Header -->
                    <div class="px-5 sm:px-6 py-3.5 sm:py-4 border-b border-slate-100 dark:border-slate-800/90 flex items-center justify-between gap-3 shrink-0">
                        <div class="flex items-center gap-3 min-w-0">
                            <div
                                v-if="$slots.icon"
                                :class="['w-9 h-9 sm:w-10 sm:h-10 rounded-2xl flex items-center justify-center shrink-0', iconBg]"
                            >
                                <slot name="icon" />
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm sm:text-base font-bold text-[#1B1642] dark:text-white truncate">
                                    {{ title }}
                                </h3>
                                <p v-if="subtitle" class="text-[11px] sm:text-xs text-slate-500 dark:text-slate-400 truncate mt-0.5">
                                    {{ subtitle }}
                                </p>
                            </div>
                        </div>

                        <button
                            type="button"
                            @click="emit('close')"
                            class="w-9 h-9 rounded-xl flex items-center justify-center text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors cursor-pointer shrink-0"
                            title="Tutup (Esc)"
                        >
                            <X class="w-4 h-4" />
                        </button>
                    </div>

                    <!-- Scrollable Body -->
                    <div
                        :class="[
                            'flex-1 min-h-0 overflow-y-auto overscroll-contain px-5 sm:px-6 py-4 sm:py-5',
                            bodyClass,
                        ]"
                    >
                        <slot />
                    </div>

                    <!-- Sticky Footer -->
                    <div
                        v-if="$slots.footer"
                        class="px-5 sm:px-6 pt-3.5 pb-[max(0.875rem,env(safe-area-inset-bottom))] sm:py-4 border-t border-slate-100 dark:border-slate-800/90 bg-slate-50/90 dark:bg-[#0f152a] shrink-0"
                    >
                        <slot name="footer" />
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
