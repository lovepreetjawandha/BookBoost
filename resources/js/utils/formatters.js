/**
 * Format a numeric or string dollar amount as "$0.00".
 */
export function formatCurrency(value) {
    const numeric = Number(value ?? 0);
    if (!Number.isFinite(numeric)) {
        return '$0.00';
    }

    return `$${numeric.toFixed(2)}`;
}

/**
 * Return today's local calendar date as "YYYY-MM-DD".
 */
export function getLocalTodayDateString() {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

/**
 * Parse a "YYYY-MM-DD" date string into a local Date without UTC offset shifts.
 */
function parseLocalDateOnly(dateString) {
    if (typeof dateString !== 'string') {
        return null;
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateString.trim());
    if (!match) {
        return null;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const parsed = new Date(year, month - 1, day);

    if (
        parsed.getFullYear() !== year ||
        parsed.getMonth() !== month - 1 ||
        parsed.getDate() !== day
    ) {
        return null;
    }

    return parsed;
}

/**
 * Add a whole number of calendar days to a "YYYY-MM-DD" string and return "YYYY-MM-DD".
 */
export function addDaysToDateString(dateString, days) {
    const parsed = parseLocalDateOnly(dateString);
    const wholeDays = Number(days);

    if (!parsed || !Number.isFinite(wholeDays)) {
        return '';
    }

    parsed.setDate(parsed.getDate() + wholeDays);
    const year = parsed.getFullYear();
    const month = String(parsed.getMonth() + 1).padStart(2, '0');
    const day = String(parsed.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

/**
 * Format a "YYYY-MM-DD" or ISO date string for display (e.g., "Dec 15, 2026").
 */
export function formatDisplayDate(dateString) {
    if (!dateString) {
        return '—';
    }

    const localDate = parseLocalDateOnly(dateString);
    const target = localDate || new Date(dateString);

    if (Number.isNaN(target.getTime())) {
        return String(dateString);
    }

    return target.toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}
