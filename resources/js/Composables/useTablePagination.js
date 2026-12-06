import { computed, ref, unref, watch } from 'vue';

const STORAGE_PREFIX = 'radiusops:pagination:';

const readState = (key, defaultPerPage) => {
    if (typeof window === 'undefined') {
        return { page: 1, perPage: defaultPerPage };
    }
    try {
        const raw = window.sessionStorage.getItem(`${STORAGE_PREFIX}${key}`);
        if (!raw) return { page: 1, perPage: defaultPerPage };
        const parsed = JSON.parse(raw);
        const page = Math.max(1, parseInt(parsed?.page, 10) || 1);
        const perPage = Math.max(1, parseInt(parsed?.perPage, 10) || defaultPerPage);
        return { page, perPage };
    } catch {
        return { page: 1, perPage: defaultPerPage };
    }
};

const writeState = (key, page, perPage) => {
    if (typeof window === 'undefined') return;
    try {
        window.sessionStorage.setItem(
            `${STORAGE_PREFIX}${key}`,
            JSON.stringify({ page: Math.max(1, Number(page) || 1), perPage: Math.max(1, Number(perPage) || 25) })
        );
    } catch {
        // Ignore storage quota / private-mode errors
    }
};

/**
 * Reusable client-side table pagination with automatic sessionStorage persistence
 * across Inertia page navigation (e.g. leaving Users page 10 and returning stays on page 10).
 *
 * @param {string | (() => string)} keyOrGetter
 * @param {import('vue').Ref<Array>} itemsRef
 * @param {{ defaultPerPage?: number, resetOn?: Array }} options
 */
export function useTablePagination(keyOrGetter, itemsRef, options = {}) {
    const defaultPerPage = options.defaultPerPage ?? 25;
    const resetOn = options.resetOn ?? [];

    const resolveKey = () => (typeof keyOrGetter === 'function' ? keyOrGetter() : unref(keyOrGetter));

    const initial = readState(resolveKey(), defaultPerPage);
    const currentPage = ref(initial.page);
    const perPage = ref(initial.perPage);

    const clampPage = () => {
        const len = itemsRef.value?.length ?? 0;
        const maxPage = Math.max(1, Math.ceil(len / Math.max(1, perPage.value)));
        if (currentPage.value > maxPage) {
            currentPage.value = maxPage;
        }
        if (currentPage.value < 1) {
            currentPage.value = 1;
        }
    };

    // Clamp right after restoring initial state so we never render an empty out-of-range page
    clampPage();

    // Persist whenever page or perPage changes
    watch([currentPage, perPage], ([page, size]) => {
        writeState(resolveKey(), page, size);
    });

    // If dynamic key changes (e.g., switching tabs on Profiles), restore that tab's saved pagination
    if (typeof keyOrGetter === 'function') {
        watch(keyOrGetter, (nextKey) => {
            const restored = readState(nextKey, defaultPerPage);
            perPage.value = restored.perPage;
            currentPage.value = restored.page;
            clampPage();
        });
    }

    // Clamp safely if total items shrink (e.g., deleting items on the last page)
    watch(
        () => itemsRef.value?.length ?? 0,
        () => {
            clampPage();
        }
    );

    // Reset to page 1 ONLY when explicit filter/search inputs change (not on initial mount)
    if (resetOn.length > 0) {
        watch(resetOn, () => {
            currentPage.value = 1;
        });
    }

    const paginatedItems = computed(() => {
        const items = itemsRef.value || [];
        const start = (currentPage.value - 1) * perPage.value;
        return items.slice(start, start + perPage.value);
    });

    return {
        currentPage,
        perPage,
        paginatedItems,
    };
}
