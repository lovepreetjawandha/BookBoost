import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createPinia, setActivePinia } from 'pinia';
import api from '../../../resources/js/services/api.js';
import { usePromotionsStore } from '../../../resources/js/stores/promotions.js';
import {
    findNextEligibleDate,
    isDateInBlockedWindows,
    isValidPromotionDate,
    isoWeekdaysToDisabledPickerDays,
    parseLocalDateOnly,
} from '../../../resources/js/utils/promotionScheduling.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..', '..');

test('isoWeekdaysToDisabledPickerDays maps ISO weekdays to vue-datepicker JS weekday indices', () => {
    assert.deepEqual(isoWeekdaysToDisabledPickerDays([1]), [0, 2, 3, 4, 5, 6]);
    assert.deepEqual(isoWeekdaysToDisabledPickerDays([2]), [0, 1, 3, 4, 5, 6]);
    assert.deepEqual(isoWeekdaysToDisabledPickerDays([1, 4]), [0, 2, 3, 5, 6]);
    assert.deepEqual(isoWeekdaysToDisabledPickerDays([7]), [1, 2, 3, 4, 5, 6]);
    assert.deepEqual(isoWeekdaysToDisabledPickerDays(null), []);
    assert.deepEqual(isoWeekdaysToDisabledPickerDays([]), []);
});

test('isDateInBlockedWindows blocks inclusive 30-day windows and allows boundary days without UTC shift', () => {
    // Source promotion on 2026-12-30 with 30-day cooldown => blocked 2026-12-01..2027-01-28 (or 2026-12-01..2027-01-29 in test spec)
    const blockedWindows = [
        {
            start_date: '2026-12-01',
            end_date: '2027-01-29',
            source_promotion_date: '2026-12-30',
            plan_name: 'Book of the Day',
        },
    ];

    // String checks (inclusive boundaries)
    assert.equal(isDateInBlockedWindows('2026-11-30', blockedWindows), false);
    assert.equal(isDateInBlockedWindows('2026-12-01', blockedWindows), true);
    assert.equal(isDateInBlockedWindows('2026-12-30', blockedWindows), true);
    assert.equal(isDateInBlockedWindows('2027-01-29', blockedWindows), true);
    assert.equal(isDateInBlockedWindows('2027-01-30', blockedWindows), false);

    // Local Date objects (late evening & midnight) must not shift across UTC day boundaries
    assert.equal(isDateInBlockedWindows(new Date(2026, 10, 30, 23, 59), blockedWindows), false);
    assert.equal(isDateInBlockedWindows(new Date(2026, 11, 1, 0, 0), blockedWindows), true);
    assert.equal(isDateInBlockedWindows(new Date(2027, 0, 29, 23, 59), blockedWindows), true);
    assert.equal(isDateInBlockedWindows(new Date(2027, 0, 30, 0, 0), blockedWindows), false);

    assert.equal(isDateInBlockedWindows('2026-12-15', []), false);
});

test('isValidPromotionDate validates serverToday, allowedWeekdays, and blockedWindows with clear reasons', () => {
    const blockedWindows = [
        {
            start_date: '2026-12-01',
            end_date: '2027-01-29',
            source_promotion_date: '2026-12-30',
            plan_name: 'Newsletter Spotlight',
        },
    ];

    const pastResult = isValidPromotionDate('2026-11-15', {
        serverToday: '2026-11-16',
        allowedWeekdays: [1],
        blockedWindows,
    });
    assert.equal(pastResult.valid, false);
    assert.match(pastResult.reason, /past/i);

    // 2026-11-17 is Tuesday (ISO 2); plan only allows Monday (ISO 1)
    const wrongWeekday = isValidPromotionDate('2026-11-17', {
        serverToday: '2026-11-16',
        allowedWeekdays: [1],
        blockedWindows,
    });
    assert.equal(wrongWeekday.valid, false);
    assert.match(wrongWeekday.reason, /Monday/i);

    // 2026-12-07 is Monday (ISO 1), inside blocked window
    const blockedDate = isValidPromotionDate('2026-12-07', {
        serverToday: '2026-11-16',
        allowedWeekdays: [1],
        blockedWindows,
    });
    assert.equal(blockedDate.valid, false);
    assert.match(blockedDate.reason, /30 days|cooldown|already has/i);

    // 2026-11-23 is Monday (ISO 1), outside blocked window, >= serverToday
    const validMonday = isValidPromotionDate('2026-11-23', {
        serverToday: '2026-11-16',
        allowedWeekdays: [1],
        blockedWindows,
    });
    assert.deepEqual(validMonday, { valid: true, reason: '' });

    // Any weekday when allowedWeekdays is null
    const validAnyDay = isValidPromotionDate('2026-11-18', {
        serverToday: '2026-11-16',
        allowedWeekdays: null,
        blockedWindows,
    });
    assert.deepEqual(validAnyDay, { valid: true, reason: '' });
});

test('findNextEligibleDate finds earliest valid Monday/Tuesday outside any 30-day blocked window', () => {
    const blockedWindows = [
        {
            start_date: '2026-12-01',
            end_date: '2027-01-29',
            source_promotion_date: '2026-12-30',
            plan_name: 'Book of the Day',
        },
    ];

    // 2026-12-16 is Wednesday. First Monday after 2027-01-29 is 2027-02-01.
    assert.equal(
        findNextEligibleDate('2026-12-16', {
            allowedWeekdays: [1],
            blockedWindows,
        }),
        '2027-02-01',
    );

    // First Tuesday after 2027-01-29 is 2027-02-02.
    assert.equal(
        findNextEligibleDate('2026-12-16', {
            allowedWeekdays: [2],
            blockedWindows,
        }),
        '2027-02-02',
    );

    // Any weekday: 2027-01-30 is first day after blocked window.
    assert.equal(
        findNextEligibleDate('2026-12-16', {
            allowedWeekdays: null,
            blockedWindows,
        }),
        '2027-01-30',
    );

    // When serverToday itself is eligible (2026-12-14 is Monday), return serverToday.
    assert.equal(
        findNextEligibleDate('2026-12-14', {
            allowedWeekdays: [1],
            blockedWindows: [],
        }),
        '2026-12-14',
    );

    // When horizonDays is too small to clear blocked window, return empty string.
    assert.equal(
        findNextEligibleDate('2026-12-16', {
            allowedWeekdays: [1],
            blockedWindows,
            horizonDays: 10,
        }),
        '',
    );
});

test('parseLocalDateOnly parses valid YYYY-MM-DD dates locally and rejects invalid dates', () => {
    const parsed = parseLocalDateOnly('2026-12-01');
    assert.ok(parsed instanceof Date);
    assert.equal(parsed.getFullYear(), 2026);
    assert.equal(parsed.getMonth(), 11);
    assert.equal(parsed.getDate(), 1);

    assert.equal(parseLocalDateOnly('2026-02-30'), null);
    assert.equal(parseLocalDateOnly('invalid'), null);
});

test('usePromotionsStore fetchEligibility and cancelOrder update state and hit public_token endpoints', async () => {
    setActivePinia(createPinia());
    const promotionsStore = usePromotionsStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];
    const bookToken = 'BookTok1234567890AbCdEfG';
    const orderToken = 'OrdTok1234567890AbCdEfGh';

    promotionsStore.orders = [
        { public_token: orderToken, status: 'pending' },
    ];

    api.defaults.adapter = async (config) => {
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
        });

        if (config.url === `/author/books/${bookToken}/promotion-eligibility`) {
            return {
                data: {
                    success: true,
                    data: {
                        server_today: '2026-12-16',
                        book: { public_token: bookToken, title: 'Sample Book' },
                        plans: [{ id: 1, name: 'Standard', eligible: true, ineligible_reason: null }],
                        blocked_windows: [],
                    },
                },
                status: 200,
                statusText: 'OK',
                headers: {},
                config,
            };
        }

        if (config.url === `/author/orders/${orderToken}/cancel`) {
            return {
                data: {
                    success: true,
                    data: { public_token: orderToken, status: 'failed' },
                },
                status: 200,
                statusText: 'OK',
                headers: {},
                config,
            };
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const eligibility = await promotionsStore.fetchEligibility(bookToken);
        assert.equal(eligibility.server_today, '2026-12-16');
        assert.equal(promotionsStore.eligibility.book.public_token, bookToken);
        assert.equal(promotionsStore.eligibilityLoading, false);

        const cancelled = await promotionsStore.cancelOrder(orderToken);
        assert.equal(cancelled.status, 'failed');
        assert.equal(promotionsStore.orders[0].status, 'failed');
        assert.equal(promotionsStore.cancelLoading, false);

        assert.deepEqual(calls, [
            { method: 'GET', url: `/author/books/${bookToken}/promotion-eligibility` },
            { method: 'POST', url: `/author/orders/${orderToken}/cancel` },
        ]);
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('AuthorPromoteView wires book-first flow, VueDatePicker v14 props, eligibility, and order cancel', async () => {
    const source = await fs.readFile(
        path.join(ROOT_DIR, 'resources/js/views/author/AuthorPromoteView.vue'),
        'utf8',
    );

    assert.match(source, /import\s+\{\s*VueDatePicker\s*\}\s+from\s+'@vuepic\/vue-datepicker'/);
    assert.match(source, /@vuepic\/vue-datepicker\/dist\/main\.css/);
    assert.match(source, /1\.\s*Select published book/);
    assert.match(source, /2\.\s*Choose promotion package/);
    assert.match(source, /3\.\s*Choose promotion date/);
    assert.match(source, /:time-config="\{\s*enableTimePicker:\s*false\s*\}"/);
    assert.match(source, /model-type="yyyy-MM-dd"/);
    assert.match(source, /promotionsStore\.fetchEligibility/);
    assert.match(source, /promotionsStore\.cancelOrder/);
    assert.match(source, /\.bookboost-datepicker\s+\.dp--theme-light/);
    assert.match(source, /\.bookboost-datepicker--error\s+\.dp--theme-light/);
});

test('AuthorPromoteView clears stale selection and disables cards/datepicker on eligibilityError and refreshes on 422', async () => {
    const source = await fs.readFile(
        path.join(ROOT_DIR, 'resources/js/views/author/AuthorPromoteView.vue'),
        'utf8',
    );

    const fetchEligibilityMatch = source.match(
        /async function fetchBookEligibility\([\s\S]*?\n\}/,
    );
    assert.ok(fetchEligibilityMatch, 'fetchBookEligibility function should exist');
    const fetchEligibilityBody = fetchEligibilityMatch[0];
    const catchBlockMatch = fetchEligibilityBody.match(/\} catch \(error\) \{[\s\S]*?\n    \}/);
    assert.ok(catchBlockMatch, 'fetchBookEligibility catch block should exist');
    const catchBlock = catchBlockMatch[0];

    assert.match(fetchEligibilityBody, /promotionsStore\.eligibility\s*=\s*null;/);
    assert.match(catchBlock, /promotionsStore\.eligibility\s*=\s*null;/);
    assert.match(catchBlock, /selectedPlanId\.value\s*=\s*null;/);
    assert.match(catchBlock, /promotionDate\.value\s*=\s*'';/);
    assert.match(catchBlock, /planSwitchNotice\.value\s*=\s*'';/);

    const handleBookChangeMatch = source.match(/function handleBookChange\(\)\s*\{[\s\S]*?\n\}/);
    assert.ok(handleBookChangeMatch, 'handleBookChange function should exist');
    assert.match(handleBookChangeMatch[0], /promotionsStore\.eligibility\s*=\s*null;/);

    const handleSelectPlanMatch = source.match(/function handleSelectPlan\(plan\)\s*\{[\s\S]*?\n\}/);
    assert.ok(handleSelectPlanMatch, 'handleSelectPlan function should exist');
    assert.match(handleSelectPlanMatch[0], /eligibilityError\.value/);
    assert.match(handleSelectPlanMatch[0], /!plan\.eligible/);

    // Plan cards and VueDatePicker must be disabled while eligibilityError/bookPromotionBlock is truthy or plan is ineligible
    assert.match(
        source,
        /:disabled="Boolean\(eligibilityError\)\s*\|\|\s*Boolean\(bookPromotionBlock\?\.blocked\)\s*\|\|\s*!plan\.eligible\s*\|\|\s*promotionsStore\.eligibilityLoading"/,
    );
    assert.match(
        source,
        /:disabled="Boolean\(eligibilityError\)\s*\|\|\s*Boolean\(bookPromotionBlock\?\.blocked\)\s*\|\|\s*!selectedBook\s*\|\|\s*!selectedPlan\s*\|\|\s*!selectedPlan\.eligible\s*\|\|\s*promotionsStore\.eligibilityLoading"/,
    );

    // Blocked windows list uses composite key and clamps start_date to serverToday
    assert.match(
        source,
        /:key="`\$\{windowItem\.source_promotion_date\}-\$\{windowItem\.start_date\}-\$\{index\}`"/,
    );
    assert.match(
        source,
        /windowItem\.start_date\s*<\s*serverToday\s*\?\s*serverToday\s*:\s*windowItem\.start_date/,
    );

    // 422 checkout error silently refreshes eligibility without clearing validation errors
    const proceedMatch = source.match(/async function handleProceedToCheckout\(\)\s*\{[\s\S]*?\n\}/);
    assert.ok(proceedMatch, 'handleProceedToCheckout function should exist');
    assert.match(
        proceedMatch[0],
        /error\?\.response\?\.status\s*===\s*422[\s\S]*?try\s*\{[\s\S]*?await\s+promotionsStore\.fetchEligibility\(selectedBookToken\.value\)[\s\S]*?\}\s*catch/,
    );
});

