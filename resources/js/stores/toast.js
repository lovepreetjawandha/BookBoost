import { defineStore } from 'pinia';
import { ref } from 'vue';

let nextToastId = 1;

export const useToastStore = defineStore('toast', () => {
    const toasts = ref([]);

    function dismiss(id) {
        toasts.value = toasts.value.filter((item) => item.id !== id);
    }

    function show({ type = 'info', title = '', message = '', duration = 4500 } = {}) {
        if (!message && !title) {
            return null;
        }

        const id = nextToastId++;
        const entry = { id, type, title, message };
        toasts.value = [...toasts.value, entry];

        if (duration > 0) {
            setTimeout(() => {
                dismiss(id);
            }, duration);
        }

        return id;
    }

    function success(message, title = 'Success') {
        return show({ type: 'success', title, message });
    }

    function error(message, title = 'Error') {
        return show({ type: 'error', title, message, duration: 6000 });
    }

    function info(message, title = 'Notice') {
        return show({ type: 'info', title, message });
    }

    function warning(message, title = 'Attention') {
        return show({ type: 'warning', title, message, duration: 5500 });
    }

    function clear() {
        toasts.value = [];
    }

    return {
        toasts,
        show,
        success,
        error,
        info,
        warning,
        dismiss,
        clear,
    };
});
