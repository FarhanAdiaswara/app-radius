import { ref, onMounted } from 'vue';

const isDark = ref(false);

function applyTheme(dark) {
    isDark.value = dark;
    const root = document.documentElement;
    if (dark) {
        root.classList.add('dark');
    } else {
        root.classList.remove('dark');
    }
    try {
        localStorage.setItem('radius_theme', dark ? 'dark' : 'light');
    } catch {
        // Ignore storage restrictions
    }
}

export function useTheme() {
    onMounted(() => {
        try {
            const saved = localStorage.getItem('radius_theme');
            applyTheme(saved === 'dark');
        } catch {
            applyTheme(false);
        }
    });

    const toggleTheme = () => applyTheme(!isDark.value);

    return {
        isDark,
        toggleTheme,
    };
}
