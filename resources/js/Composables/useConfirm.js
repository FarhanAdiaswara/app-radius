import { reactive } from 'vue';

const state = reactive({
    open: false,
    title: 'Konfirmasi',
    message: '',
    detail: '',
    confirmText: 'Ya, Lanjutkan',
    cancelText: 'Batal',
    variant: 'danger', // 'danger' | 'warning' | 'primary'
    resolver: null,
});

export function useConfirm() {
    const confirm = (options = {}) => {
        if (typeof options === 'string') {
            options = { message: options };
        }

        return new Promise((resolve) => {
            state.title = options.title || 'Konfirmasi Aksi';
            state.message = options.message || 'Apakah Anda yakin ingin melanjutkan tindakan ini?';
            state.detail = options.detail || '';
            state.confirmText = options.confirmText || 'Ya, Lanjutkan';
            state.cancelText = options.cancelText || 'Batal';
            state.variant = options.variant || 'danger';
            state.resolver = resolve;
            state.open = true;
        });
    };

    const resolveConfirm = (value) => {
        state.open = false;
        const fn = state.resolver;
        state.resolver = null;
        if (fn) fn(value);
    };

    return {
        confirmState: state,
        confirm,
        resolveConfirm,
    };
}
