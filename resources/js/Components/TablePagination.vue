<script setup>
import { computed } from 'vue';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import AppSelect from './AppSelect.vue';

const props = defineProps({
    total: { type: Number, required: true },
    page: { type: Number, required: true },
    perPage: { type: Number, default: 25 },
    perPageOptions: { type: Array, default: () => [10, 25, 50, 100] },
});

const emit = defineEmits(['update:page', 'update:perPage']);

const totalPages = computed(() => Math.max(1, Math.ceil(props.total / props.perPage)));

const rangeStart = computed(() => (props.total === 0 ? 0 : (props.page - 1) * props.perPage + 1));
const rangeEnd = computed(() => Math.min(props.total, props.page * props.perPage));

const visiblePages = computed(() => {
    const pages = [];
    const total = totalPages.value;
    const cur = props.page;

    if (total <= 7) {
        for (let i = 1; i <= total; i++) pages.push(i);
        return pages;
    }

    pages.push(1);
    if (cur > 3) pages.push('...');

    const start = Math.max(2, cur - 1);
    const end = Math.min(total - 1, cur + 1);
    for (let i = start; i <= end; i++) pages.push(i);

    if (cur < total - 2) pages.push('...');
    pages.push(total);

    return pages;
});

const goTo = (p) => {
    if (typeof p !== 'number') return;
    const clamped = Math.max(1, Math.min(totalPages.value, p));
    if (clamped !== props.page) {
        emit('update:page', clamped);
    }
};

const changePerPage = (val) => {
    const next = Number(val);
    emit('update:perPage', next);
    emit('update:page', 1);
};
</script>

<template>
    <div
        v-if="total > 0"
        class="px-5 py-3.5 border-t border-slate-100 dark:border-slate-800/80 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs"
    >
        <!-- Left: Summary + Per Page -->
        <div class="flex flex-wrap items-center gap-3 text-slate-500 dark:text-slate-400">
            <span>
                Menampilkan <strong class="text-[#1B1642] dark:text-white">{{ rangeStart }}–{{ rangeEnd }}</strong>
                dari <strong class="text-[#1B1642] dark:text-white">{{ total }}</strong> data
            </span>

            <div class="inline-flex items-center gap-1.5">
                <span class="text-[11px]">Tampilkan</span>
                <div class="w-16">
                    <AppSelect
                        :model-value="perPage"
                        :options="perPageOptions"
                        size="xs"
                        :menu-min-width="88"
                        trigger-class="!bg-[#F6F7FB] dark:!bg-[#0E1124]"
                        @update:model-value="changePerPage"
                    />
                </div>
            </div>
        </div>

        <!-- Right: Page Buttons -->
        <div class="flex items-center gap-1">
            <button
                type="button"
                :disabled="page <= 1"
                @click="goTo(page - 1)"
                class="w-8 h-8 rounded-xl flex items-center justify-center border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0E1124] text-slate-600 dark:text-slate-300 hover:border-[#562FD6]/40 hover:text-[#562FD6] disabled:opacity-40 disabled:cursor-not-allowed transition-colors cursor-pointer"
                title="Sebelumnya"
            >
                <ChevronLeft class="w-4 h-4" />
            </button>

            <template v-for="(p, idx) in visiblePages" :key="`${p}-${idx}`">
                <span v-if="p === '...'" class="px-1.5 text-slate-400 select-none">&hellip;</span>
                <button
                    v-else
                    type="button"
                    @click="goTo(p)"
                    :class="[
                        'min-w-[32px] h-8 px-2 rounded-xl text-xs font-bold transition-all cursor-pointer',
                        p === page
                            ? 'bg-gradient-to-r from-[#562FD6] to-[#411FA8] text-white shadow-md shadow-[#562FD6]/25'
                            : 'bg-white dark:bg-[#0E1124] border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-[#562FD6]/40 hover:text-[#562FD6]',
                    ]"
                >
                    {{ p }}
                </button>
            </template>

            <button
                type="button"
                :disabled="page >= totalPages"
                @click="goTo(page + 1)"
                class="w-8 h-8 rounded-xl flex items-center justify-center border border-slate-200 dark:border-slate-700 bg-white dark:bg-[#0E1124] text-slate-600 dark:text-slate-300 hover:border-[#562FD6]/40 hover:text-[#562FD6] disabled:opacity-40 disabled:cursor-not-allowed transition-colors cursor-pointer"
                title="Berikutnya"
            >
                <ChevronRight class="w-4 h-4" />
            </button>
        </div>
    </div>
</template>
