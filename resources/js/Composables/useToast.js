import { reactive } from 'vue';

const state = reactive({
    items: [],
});

let nextId = 1;

function addToast(type, message, options = {}) {
    if (!message) return;

    const id = nextId++;
    const duration = options.duration ?? 3800;
    const defaultTitles = {
        success: 'Berhasil',
        error: 'Terjadi Kesalahan',
        warning: 'Perhatian',
        info: 'Informasi',
    };

    const item = {
        id,
        type,
        title: options.title || defaultTitles[type] || 'Notifikasi',
        message: String(message),
        duration,
    };

    state.items.push(item);

    if (state.items.length > 4) {
        state.items.shift();
    }

    if (duration > 0) {
        setTimeout(() => {
            removeToast(id);
        }, duration);
    }
}

export function removeToast(id) {
    const idx = state.items.findIndex((t) => t.id === id);
    if (idx !== -1) {
        state.items.splice(idx, 1);
    }
}

export function useToast() {
    return {
        toasts: state.items,
        removeToast,
        success: (message, options) => addToast('success', message, options),
        error: (message, options) => addToast('error', message, { duration: 5000, ...options }),
        warning: (message, options) => addToast('warning', message, { duration: 4500, ...options }),
        info: (message, options) => addToast('info', message, options),
    };
}
