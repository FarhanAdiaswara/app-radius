<script setup>
import { onBeforeUnmount, onMounted } from 'vue';
import { AlertTriangle, HelpCircle, Trash2, X } from 'lucide-vue-next';
import { useConfirm } from '../Composables/useConfirm';

const { confirmState, resolveConfirm } = useConfirm();

const onKeyDown = (e) => {
    if (e.key === 'Escape' && confirmState.open) {
        resolveConfirm(false);
    }
};

onMounted(() => window.addEventListener('keydown', onKeyDown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeyDown));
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
                v-if="confirmState.open"
                class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-[#181038]/55 backdrop-blur-xs"
                @click.self="resolveConfirm(false)"
            >
                <div class="w-full max-w-md rounded-3xl bg-white dark:bg-[#161a33] border border-slate-100 dark:border-slate-800 shadow-[0_24px_60px_-12px_rgba(37,24,104,0.35)] overflow-hidden transform transition-all">
                    <div class="p-6">
                        <div class="flex items-start justify-between gap-4">
                            <div
                                :class="[
                                    'w-12 h-12 rounded-2xl flex items-center justify-center shrink-0',
                                    confirmState.variant === 'danger'
                                        ? 'bg-rose-500/12 text-rose-500'
                                        : confirmState.variant === 'warning'
                                            ? 'bg-amber-500/15 text-amber-500'
                                            : 'bg-[#562FD6]/12 text-[#562FD6] dark:text-[#9D82FF]',
                                ]"
                            >
                                <Trash2 v-if="confirmState.variant === 'danger'" class="w-6 h-6" />
                                <AlertTriangle v-else-if="confirmState.variant === 'warning'" class="w-6 h-6" />
                                <HelpCircle v-else class="w-6 h-6" />
                            </div>

                            <button
                                type="button"
                                @click="resolveConfirm(false)"
                                class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-slate-600 dark:hover:text-slate-200 transition-colors cursor-pointer"
                            >
                                <X class="w-4 h-4" />
                            </button>
                        </div>

                        <h3 class="mt-4 text-base font-bold text-[#1B1642] dark:text-white">
                            {{ confirmState.title }}
                        </h3>

                        <p class="mt-1.5 text-sm leading-relaxed text-slate-500 dark:text-slate-400">
                            {{ confirmState.message }}
                        </p>

                        <div
                            v-if="confirmState.detail"
                            class="mt-3 px-3.5 py-2.5 rounded-2xl bg-[#F7F8FC] dark:bg-[#0f1328] border border-slate-200/70 dark:border-slate-800 text-xs font-mono font-semibold text-[#3F20A8] dark:text-[#14C3D6] break-all"
                        >
                            {{ confirmState.detail }}
                        </div>

                        <div class="mt-6 flex items-center justify-end gap-2.5">
                            <button
                                type="button"
                                @click="resolveConfirm(false)"
                                class="px-4 py-2.5 rounded-2xl text-xs font-semibold bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 transition-colors cursor-pointer"
                            >
                                {{ confirmState.cancelText }}
                            </button>

                            <button
                                type="button"
                                @click="resolveConfirm(true)"
                                :class="[
                                    'px-5 py-2.5 rounded-2xl text-xs font-semibold text-white shadow-lg transition-all cursor-pointer',
                                    confirmState.variant === 'danger'
                                        ? 'bg-gradient-to-r from-rose-500 to-pink-600 hover:from-rose-600 hover:to-pink-700 shadow-rose-500/25'
                                        : confirmState.variant === 'warning'
                                            ? 'bg-gradient-to-r from-amber-500 to-orange-500 hover:from-amber-600 hover:to-orange-600 shadow-amber-500/25'
                                            : 'bg-gradient-to-r from-[#562FD6] to-[#3E1CA8] hover:from-[#4A25B5] hover:to-[#341690] shadow-[#562FD6]/30',
                                ]"
                            >
                                {{ confirmState.confirmText }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
