import { ref } from 'vue';
import { extractApiError } from '../services/api';

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/**
 * Validate whether an input string resembles a well-formed email address.
 */
export function isValidEmail(value) {
    if (typeof value !== 'string') {
        return false;
    }

    const trimmed = value.trim();
    return trimmed.length > 0 && trimmed.length <= 255 && EMAIL_PATTERN.test(trimmed);
}

/**
 * Manage field-level and form-level validation errors from Laravel API responses.
 */
export function useValidation() {
    const errors = ref({});
    const generalError = ref(null);

    function hasError(field) {
        const entry = errors.value?.[field];

        return Array.isArray(entry) ? entry.length > 0 : Boolean(entry);
    }

    function getError(field) {
        const entry = errors.value?.[field];

        if (Array.isArray(entry)) {
            return entry[0] ?? null;
        }

        return typeof entry === 'string' && entry.length > 0 ? entry : null;
    }

    function setFieldError(field, message) {
        errors.value = {
            ...errors.value,
            [field]: Array.isArray(message) ? message : [message],
        };
    }

    function clearError(field) {
        if (!errors.value || !(field in errors.value)) {
            return;
        }

        const next = { ...errors.value };
        delete next[field];
        errors.value = next;
    }

    function clearErrors() {
        errors.value = {};
        generalError.value = null;
    }

    function setErrorsFromResponse(err, fallback = 'Please check the highlighted fields.') {
        const responseData = err?.response?.data;
        const fieldErrors = err?.validationErrors || responseData?.errors;

        if (fieldErrors && typeof fieldErrors === 'object' && Object.keys(fieldErrors).length > 0) {
            errors.value = { ...fieldErrors };
            generalError.value =
                err?.normalizedMessage ||
                (typeof responseData?.error === 'string' ? responseData.error : null);
        } else {
            errors.value = {};
            generalError.value = extractApiError(err, fallback);
        }

        return {
            errors: errors.value,
            message: generalError.value || extractApiError(err, fallback),
        };
    }

    return {
        errors,
        generalError,
        hasError,
        getError,
        setFieldError,
        clearError,
        clearErrors,
        setErrorsFromResponse,
    };
}
