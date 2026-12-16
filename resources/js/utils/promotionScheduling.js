const JS_WEEKDAYS = [0, 1, 2, 3, 4, 5, 6];

const ISO_WEEKDAY_NAMES = {
    1: 'Monday',
    2: 'Tuesday',
    3: 'Wednesday',
    4: 'Thursday',
    5: 'Friday',
    6: 'Saturday',
    7: 'Sunday',
};

/**
 * Parse a "YYYY-MM-DD" string into a local Date (midnight local time) without UTC offset shifts.
 */
export function parseLocalDateOnly(dateString) {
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
 * Format a Date instance into a local "YYYY-MM-DD" string without UTC conversion.
 */
export function formatLocalDate(date) {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return '';
    }

    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

/**
 * Normalize a Date or "YYYY-MM-DD" string into a local "YYYY-MM-DD" string.
 */
function normalizeToDateString(dateValue) {
    if (dateValue instanceof Date) {
        return formatLocalDate(dateValue);
    }

    if (typeof dateValue === 'string') {
        const parsed = parseLocalDateOnly(dateValue);
        return parsed ? formatLocalDate(parsed) : '';
    }

    return '';
}

/**
 * Convert ISO-8601 allowed weekdays (1=Mon..7=Sun) into disabled JS weekday numbers (0=Sun..6=Sat)
 * expected by @vuepic/vue-datepicker `filters.weekDays`.
 */
export function isoWeekdaysToDisabledPickerDays(allowedWeekdays) {
    if (!Array.isArray(allowedWeekdays) || allowedWeekdays.length === 0) {
        return [];
    }

    const allowedJsDays = new Set();

    for (const rawDay of allowedWeekdays) {
        const isoDay = Number(rawDay);
        if (!Number.isInteger(isoDay) || isoDay < 1 || isoDay > 7) {
            continue;
        }

        allowedJsDays.add(isoDay === 7 ? 0 : isoDay);
    }

    if (allowedJsDays.size === 0) {
        return [];
    }

    return JS_WEEKDAYS.filter((day) => !allowedJsDays.has(day));
}

/**
 * Find the matching cooldown window for a Date or "YYYY-MM-DD" string, or null if clear.
 */
export function findMatchingBlockedWindow(dateValue, blockedWindows = []) {
    if (!Array.isArray(blockedWindows) || blockedWindows.length === 0) {
        return null;
    }

    const dateString = normalizeToDateString(dateValue);
    if (!dateString) {
        return null;
    }

    for (const windowItem of blockedWindows) {
        const startDate = normalizeToDateString(windowItem?.start_date);
        const endDate = normalizeToDateString(windowItem?.end_date);

        if (startDate && endDate && dateString >= startDate && dateString <= endDate) {
            return windowItem;
        }
    }

    return null;
}

/**
 * Return true when a Date or "YYYY-MM-DD" string falls inside any inclusive blocked cooldown window.
 */
export function isDateInBlockedWindows(dateValue, blockedWindows = []) {
    return findMatchingBlockedWindow(dateValue, blockedWindows) !== null;
}

/**
 * Format ISO weekday numbers (1=Mon..7=Sun) into a human-readable list (e.g. "Monday, Tuesday").
 */
export function formatAllowedWeekdayNames(allowedWeekdays) {
    if (!Array.isArray(allowedWeekdays) || allowedWeekdays.length === 0) {
        return '';
    }

    return allowedWeekdays
        .map((day) => ISO_WEEKDAY_NAMES[Number(day)])
        .filter(Boolean)
        .join(', ');
}

/**
 * Validate a candidate "YYYY-MM-DD" promotion start date against serverToday, allowedWeekdays, and blockedWindows.
 */
export function isValidPromotionDate(
    dateString,
    { serverToday = '', allowedWeekdays = null, blockedWindows = [] } = {},
) {
    const parsed = parseLocalDateOnly(dateString);
    if (!parsed) {
        return {
            valid: false,
            reason: 'Please choose a valid promotion start date.',
        };
    }

    const normalizedDate = formatLocalDate(parsed);
    const normalizedToday = normalizeToDateString(serverToday);

    if (normalizedToday && normalizedDate < normalizedToday) {
        return {
            valid: false,
            reason: 'Promotion start date cannot be in the past.',
        };
    }

    if (Array.isArray(allowedWeekdays) && allowedWeekdays.length > 0) {
        const allowedSet = new Set(
            allowedWeekdays
                .map((day) => Number(day))
                .filter((day) => Number.isInteger(day) && day >= 1 && day <= 7),
        );

        const jsDay = parsed.getDay();
        const isoDay = jsDay === 0 ? 7 : jsDay;

        if (allowedSet.size > 0 && !allowedSet.has(isoDay)) {
            const weekdayNames = formatAllowedWeekdayNames(Array.from(allowedSet).sort((a, b) => a - b));
            return {
                valid: false,
                reason: weekdayNames
                    ? `This promotion plan only runs on ${weekdayNames}.`
                    : 'The selected promotion plan is not available on this weekday.',
            };
        }
    }

    const blockingWindow = findMatchingBlockedWindow(normalizedDate, blockedWindows);
    if (blockingWindow) {
        const sourceDate = blockingWindow.source_promotion_date;
        const planName = blockingWindow.plan_name;

        if (sourceDate) {
            return {
                valid: false,
                reason: `This book already has a paid promotion${planName ? ` (${planName})` : ''} on ${sourceDate}. Promotions must be at least 30 days apart.`,
            };
        }

        return {
            valid: false,
            reason: 'This date falls within the 30-day cooldown window of another promotion for this book.',
        };
    }

    return {
        valid: true,
        reason: '',
    };
}

/**
 * Find the earliest eligible "YYYY-MM-DD" date starting from serverToday within horizonDays.
 */
export function findNextEligibleDate(
    serverToday,
    { allowedWeekdays = null, blockedWindows = [], horizonDays = 365 } = {},
) {
    const start = parseLocalDateOnly(serverToday);
    if (!start) {
        return '';
    }

    const maxOffset = Math.max(0, Number.isFinite(Number(horizonDays)) ? Math.floor(Number(horizonDays)) : 365);

    for (let offset = 0; offset <= maxOffset; offset += 1) {
        const candidate = new Date(start.getFullYear(), start.getMonth(), start.getDate() + offset);
        const candidateString = formatLocalDate(candidate);

        if (
            isValidPromotionDate(candidateString, {
                serverToday,
                allowedWeekdays,
                blockedWindows,
            }).valid
        ) {
            return candidateString;
        }
    }

    return '';
}
