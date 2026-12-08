<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Check, ChevronDown, Search } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: [String, Number, Boolean, null], default: '' },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Pilih opsi...' },
    size: { type: String, default: 'md' }, // 'xs' | 'sm' | 'md'
    searchable: { type: Boolean, default: false },
    searchPlaceholder: { type: String, default: 'Cari opsi...' },
    disabled: { type: Boolean, default: false },
    error: { type: Boolean, default: false },
    warning: { type: Boolean, default: false },
    title: { type: String, default: '' },
    triggerClass: { type: String, default: '' },
    menuMinWidth: { type: Number, default: 0 },
});

const emit = defineEmits(['update:modelValue', 'change']);

const isOpen = ref(false);
const searchQuery = ref('');
const highlightedIndex = ref(-1);
const openUpward = ref(false);
const triggerRef = ref(null);
const menuRef = ref(null);
const searchInputRef = ref(null);

const menuStyle = ref({});

const normalizedOptions = computed(() =>
    props.options.map((opt) => {
        if (opt !== null && typeof opt === 'object') {
            return {
                value: opt.value,
                label: opt.label ?? String(opt.value ?? ''),
                description: opt.description || '',
                badge: opt.badge || '',
                disabled: Boolean(opt.disabled),
            };
        }
        return {
            value: opt,
            label: String(opt),
            description: '',
            badge: '',
            disabled: false,
        };
    })
);

const isSearchEnabled = computed(() => props.searchable || normalizedOptions.value.length >= 9);

const filteredOptions = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    if (!q) return normalizedOptions.value;
    return normalizedOptions.value.filter(
        (opt) =>
            opt.label.toLowerCase().includes(q) ||
            opt.description.toLowerCase().includes(q) ||
            opt.badge.toLowerCase().includes(q)
    );
});

const selectedOption = computed(() =>
    normalizedOptions.value.find((opt) => opt.value === props.modelValue) || null
);

const displayLabel = computed(() => {
    if (selectedOption.value) return selectedOption.value.label;
    return props.placeholder;
});

const isPlaceholderShown = computed(
    () => !selectedOption.value || (selectedOption.value.value === '' && props.modelValue === '')
);

const sizeClasses = computed(() => {
    if (props.size === 'xs') {
        return 'pl-2.5 pr-7 py-1 text-xs rounded-xl font-semibold';
    }
    if (props.size === 'sm') {
        return 'pl-3 pr-8 py-1.5 text-xs rounded-xl font-medium';
    }
    return 'pl-3.5 pr-9 py-2.5 text-sm rounded-xl';
});

const iconPositionClass = computed(() => {
    if (props.size === 'xs') return 'right-2 w-3.5 h-3.5';
    if (props.size === 'sm') return 'right-2.5 w-3.5 h-3.5';
    return 'right-3 w-4 h-4';
});

const updatePosition = () => {
    if (!triggerRef.value || typeof window === 'undefined') return;
    const rect = triggerRef.value.getBoundingClientRect();
    const viewportW = window.innerWidth;
    const viewportH = window.innerHeight;

    const estimatedMenuH = Math.min(280, Math.max(120, filteredOptions.value.length * 42 + (isSearchEnabled.value ? 52 : 16)));
    const spaceBelow = viewportH - rect.bottom - 12;
    const spaceAbove = rect.top - 12;

    const flipUp = spaceBelow < estimatedMenuH && spaceAbove > spaceBelow;
    openUpward.value = flipUp;

    const width = Math.max(rect.width, props.menuMinWidth || 0);
    const maxAllowedWidth = viewportW - 16;
    const finalWidth = Math.min(width, maxAllowedWidth);

    let left = rect.left;
    if (left + finalWidth > viewportW - 8) {
        left = Math.max(8, viewportW - finalWidth - 8);
    }

    const style = {
        position: 'fixed',
        left: `${Math.round(left)}px`,
        width: `${Math.round(finalWidth)}px`,
        zIndex: 80,
    };

    if (flipUp) {
        style.bottom = `${Math.round(viewportH - rect.top + 6)}px`;
    } else {
        style.top = `${Math.round(rect.bottom + 6)}px`;
    }

    menuStyle.value = style;
};

const openMenu = async () => {
    if (props.disabled) return;
    isOpen.value = true;
    searchQuery.value = '';
    const idx = normalizedOptions.value.findIndex((o) => o.value === props.modelValue);
    highlightedIndex.value = idx >= 0 ? idx : 0;
    await nextTick();
    updatePosition();
    if (isSearchEnabled.value) {
        await nextTick();
        searchInputRef.value?.focus();
    }
};

const closeMenu = () => {
    isOpen.value = false;
    searchQuery.value = '';
};

const toggleMenu = () => {
    if (isOpen.value) closeMenu();
    else openMenu();
};

const selectOption = (opt) => {
    if (opt.disabled) return;
    const changed = opt.value !== props.modelValue;
    emit('update:modelValue', opt.value);
    if (changed) {
        emit('change', opt.value);
    }
    closeMenu();
    triggerRef.value?.focus();
};

const onTriggerKeydown = (e) => {
    if (props.disabled) return;

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (!isOpen.value) {
            openMenu();
        } else if (filteredOptions.value.length > 0) {
            highlightedIndex.value = (highlightedIndex.value + 1) % filteredOptions.value.length;
        }
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (!isOpen.value) {
            openMenu();
        } else if (filteredOptions.value.length > 0) {
            highlightedIndex.value =
                (highlightedIndex.value - 1 + filteredOptions.value.length) % filteredOptions.value.length;
        }
    } else if (e.key === 'Enter' || e.key === ' ') {
        if (!isOpen.value) {
            e.preventDefault();
            openMenu();
        } else if (e.key === 'Enter' && highlightedIndex.value >= 0 && filteredOptions.value[highlightedIndex.value]) {
            e.preventDefault();
            selectOption(filteredOptions.value[highlightedIndex.value]);
        }
    } else if (e.key === 'Escape' && isOpen.value) {
        e.preventDefault();
        e.stopPropagation();
        closeMenu();
    }
};

const onDocumentMousedown = (e) => {
    if (!isOpen.value) return;
    if (triggerRef.value?.contains(e.target) || menuRef.value?.contains(e.target)) {
        return;
    }
    closeMenu();
};

const onDocumentKeydown = (e) => {
    if (e.key === 'Escape' && isOpen.value) {
        e.preventDefault();
        e.stopPropagation();
        closeMenu();
        triggerRef.value?.focus();
    }
};

const onViewportChange = (e) => {
    if (!isOpen.value) return;
    if (e?.target && menuRef.value?.contains(e.target)) return;
    updatePosition();
};

watch(filteredOptions, () => {
    if (highlightedIndex.value >= filteredOptions.value.length) {
        highlightedIndex.value = filteredOptions.value.length > 0 ? 0 : -1;
    }
});

onMounted(() => {
    document.addEventListener('mousedown', onDocumentMousedown);
    document.addEventListener('keydown', onDocumentKeydown, true);
    window.addEventListener('resize', onViewportChange);
    window.addEventListener('scroll', onViewportChange, true);
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', onDocumentMousedown);
    document.removeEventListener('keydown', onDocumentKeydown, true);
    window.removeEventListener('resize', onViewportChange);
    window.removeEventListener('scroll', onViewportChange, true);
});

const focus = () => {
    triggerRef.value?.focus();
};

defineExpose({ focus });
</script>

<template>
    <div class="relative inline-block w-full">
        <button
            ref="triggerRef"
            type="button"
            :disabled="disabled"
            :title="title"
            :aria-expanded="isOpen"
            aria-haspopup="listbox"
            @click="toggleMenu"
            @keydown="onTriggerKeydown"
            :class="[
                'relative w-full text-left border transition-all duration-150 flex items-center justify-between gap-2 select-none focus:outline-none',
                disabled ? 'opacity-55 cursor-not-allowed' : 'cursor-pointer',
                sizeClasses,
                isOpen
                    ? 'border-[#562FD6] ring-2 ring-[#562FD6]/20 bg-white dark:bg-[#1a2238]'
                    : error
                        ? 'border-rose-400 ring-2 ring-rose-500/15 bg-white dark:bg-[#1a2238]'
                        : warning
                            ? 'border-amber-500 ring-2 ring-amber-500/30 bg-white dark:bg-[#1a2238]'
                            : 'border-slate-200 dark:border-slate-700/90 hover:border-[#562FD6]/45 dark:hover:border-[#7C5CFA]/60 focus-visible:border-[#562FD6] focus-visible:ring-2 focus-visible:ring-[#562FD6]/20 bg-white dark:bg-[#1a2238]',
                triggerClass,
            ]"
        >
            <span
                :class="[
                    'block truncate',
                    isPlaceholderShown && !selectedOption
                        ? 'text-slate-400 dark:text-slate-500'
                        : 'text-slate-800 dark:text-slate-100',
                ]"
            >
                {{ displayLabel }}
            </span>

            <ChevronDown
                :class="[
                    'pointer-events-none absolute top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-400 transition-transform duration-200',
                    iconPositionClass,
                    isOpen ? 'rotate-180 text-[#562FD6] dark:text-[#A78BFA]' : '',
                ]"
            />
        </button>

        <Teleport to="body">
            <Transition
                enter-active-class="transition duration-150 ease-out"
                :enter-from-class="openUpward ? 'opacity-0 translate-y-1.5 scale-[0.98]' : 'opacity-0 -translate-y-1.5 scale-[0.98]'"
                enter-to-class="opacity-100 translate-y-0 scale-100"
                leave-active-class="transition duration-100 ease-in"
                leave-from-class="opacity-100 translate-y-0 scale-100"
                :leave-to-class="openUpward ? 'opacity-0 translate-y-1 scale-[0.98]' : 'opacity-0 -translate-y-1 scale-[0.98]'"
            >
                <div
                    v-if="isOpen"
                    ref="menuRef"
                    :style="menuStyle"
                    role="listbox"
                    class="rounded-2xl border border-slate-200/90 dark:border-slate-700/90 bg-white/95 dark:bg-[#161D36]/95 backdrop-blur-md shadow-[0_18px_45px_-12px_rgba(15,23,42,0.28)] dark:shadow-[0_20px_50px_-12px_rgba(0,0,0,0.65)] overflow-hidden"
                >
                    <!-- Optional Search Box -->
                    <div v-if="isSearchEnabled" class="p-2 border-b border-slate-100 dark:border-slate-800">
                        <div class="relative">
                            <Search class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                ref="searchInputRef"
                                v-model="searchQuery"
                                type="text"
                                :placeholder="searchPlaceholder"
                                @keydown="onTriggerKeydown"
                                class="w-full pl-8 pr-2.5 py-1.5 rounded-xl text-xs border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#0e1427] text-slate-800 dark:text-slate-100 placeholder:text-slate-400 focus:outline-none focus:border-[#562FD6] focus:ring-2 focus:ring-[#562FD6]/20"
                            />
                        </div>
                    </div>

                    <!-- Options List -->
                    <div class="max-h-64 overflow-y-auto overscroll-contain p-1.5 space-y-0.5">
                        <button
                            v-for="(opt, idx) in filteredOptions"
                            :key="`${opt.value}-${idx}`"
                            type="button"
                            role="option"
                            :aria-selected="opt.value === modelValue"
                            :disabled="opt.disabled"
                            @mouseenter="highlightedIndex = idx"
                            @click="selectOption(opt)"
                            :class="[
                                'w-full flex items-center justify-between gap-2.5 px-3 py-2 rounded-xl text-left transition-colors',
                                opt.disabled ? 'opacity-45 cursor-not-allowed' : 'cursor-pointer',
                                opt.value === modelValue
                                    ? 'bg-[#562FD6]/10 dark:bg-[#562FD6]/25 text-[#4A24B7] dark:text-[#DDD6FE]'
                                    : idx === highlightedIndex
                                        ? 'bg-slate-100/90 dark:bg-slate-800/80 text-slate-900 dark:text-white'
                                        : 'text-slate-700 dark:text-slate-200 hover:bg-slate-100/80 dark:hover:bg-slate-800/70',
                            ]"
                        >
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2 min-w-0">
                                    <span
                                        :class="[
                                            'truncate min-w-0 flex-1',
                                            size === 'xs' || size === 'sm' ? 'text-xs' : 'text-[13px]',
                                            opt.value === modelValue ? 'font-bold' : 'font-medium',
                                        ]"
                                    >
                                        {{ opt.label }}
                                    </span>
                                    <span
                                        v-if="opt.badge"
                                        :title="opt.badge"
                                        class="px-1.5 py-0.5 rounded-md text-[10px] font-mono font-semibold max-w-[48%] truncate shrink-0 bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-300"
                                    >
                                        {{ opt.badge }}
                                    </span>
                                </div>
                                <div
                                    v-if="opt.description"
                                    :title="opt.description"
                                    class="text-[11px] text-slate-400 dark:text-slate-400 truncate mt-0.5"
                                >
                                    {{ opt.description }}
                                </div>
                            </div>

                            <Check
                                v-if="opt.value === modelValue"
                                class="w-4 h-4 text-[#562FD6] dark:text-[#A78BFA] shrink-0"
                            />
                        </button>

                        <div
                            v-if="filteredOptions.length === 0"
                            class="px-3 py-5 text-center text-xs text-slate-400 dark:text-slate-500"
                        >
                            Tidak ada opsi yang cocok.
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>
