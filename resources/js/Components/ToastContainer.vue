<script setup>
import { AlertTriangle, CheckCircle2, Info, X, XCircle } from 'lucide-vue-next';
import { useToast } from '../Composables/useToast';

const { toasts, removeToast } = useToast();
</script>

<template>
    <Teleport to="body">
        <div class="print:hidden fixed top-5 right-5 z-[110] flex flex-col gap-3 w-[calc(100vw-2.5rem)] max-w-sm pointer-events-none">
            <TransitionGroup
                enter-active-class="transition duration-300 ease-out"
                enter-from-class="opacity-0 translate-x-8 scale-95"
                enter-to-class="opacity-100 translate-x-0 scale-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="opacity-100 translate-x-0 scale-100"
                leave-to-class="opacity-0 translate-x-8 scale-95"
            >
                <div
                    v-for="item in toasts"
                    :key="item.id"
                    class="pointer-events-auto relative overflow-hidden rounded-2xl bg-white dark:bg-[#171c36] border border-slate-100 dark:border-slate-800 shadow-[0_14px_38px_-10px_rgba(37,24,104,0.22)] p-4"
                >
                    <div class="flex items-start gap-3">
                        <div
                            :class="[
                                'w-9 h-9 rounded-xl flex items-center justify-center shrink-0',
                                item.type === 'success' && 'bg-[#14C3D6]/15 text-[#0FA8B9] dark:text-[#22D3EE]',
                                item.type === 'error' && 'bg-rose-500/15 text-rose-500',
                                item.type === 'warning' && 'bg-amber-500/15 text-amber-500',
                                item.type === 'info' && 'bg-[#562FD6]/15 text-[#562FD6] dark:text-[#A78BFA]',
                            ]"
                        >
                            <CheckCircle2 v-if="item.type === 'success'" class="w-5 h-5" />
                            <XCircle v-else-if="item.type === 'error'" class="w-5 h-5" />
                            <AlertTriangle v-else-if="item.type === 'warning'" class="w-5 h-5" />
                            <Info v-else class="w-5 h-5" />
                        </div>

                        <div class="min-w-0 flex-1 pt-0.5">
                            <div class="text-xs font-bold text-[#1B1642] dark:text-white leading-none">
                                {{ item.title }}
                            </div>
                            <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300 break-words">
                                {{ item.message }}
                            </p>
                        </div>

                        <button
                            type="button"
                            @click="removeToast(item.id)"
                            class="p-1 rounded-lg text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-slate-600 dark:hover:text-slate-200 transition-colors cursor-pointer shrink-0"
                        >
                            <X class="w-3.5 h-3.5" />
                        </button>
                    </div>

                    <!-- Auto-dismiss progress bar -->
                    <div
                        v-if="item.duration > 0"
                        class="absolute bottom-0 left-0 right-0 h-1 bg-slate-100 dark:bg-slate-800/80"
                    >
                        <div
                            :class="[
                                'h-full toast-progress-bar',
                                item.type === 'success' && 'bg-gradient-to-r from-[#14C3D6] to-[#562FD6]',
                                item.type === 'error' && 'bg-rose-500',
                                item.type === 'warning' && 'bg-amber-500',
                                item.type === 'info' && 'bg-[#562FD6]',
                            ]"
                            :style="{ animationDuration: `${item.duration}ms` }"
                        />
                    </div>
                </div>
            </TransitionGroup>
        </div>
    </Teleport>
</template>
