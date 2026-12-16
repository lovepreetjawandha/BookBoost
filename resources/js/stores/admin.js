import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../services/api.js';
import { buildCampaignAnalyticsParams } from '../utils/campaignAnalytics.js';

export const useAdminStore = defineStore('admin', () => {
    const authors = ref([]);
    const authorsMeta = ref(null);
    const authorsLoading = ref(false);

    const orders = ref([]);
    const ordersMeta = ref(null);
    const ordersLoading = ref(false);

    const inquiries = ref([]);
    const inquiriesMeta = ref(null);
    const inquiriesLoading = ref(false);

    const subscribers = ref([]);
    const subscribersMeta = ref(null);
    const subscribersLoading = ref(false);

    const genres = ref([]);
    const genresMeta = ref(null);
    const genresLoading = ref(false);

    const campaignAnalytics = ref(null);
    const campaignAnalyticsLoading = ref(false);

    const campaigns = ref([]);
    const campaignsMeta = ref(null);
    const campaignsLoading = ref(false);

    const campaignDeliveries = ref([]);
    const campaignDeliveriesMeta = ref(null);
    const campaignDeliveriesLoading = ref(false);

    const campaignRunLoading = ref(false);
    const campaignRetryLoading = ref(false);

    const notifications = ref([]);
    const notificationsMeta = ref(null);
    const notificationsUnreadCount = ref(0);
    const notificationsLoading = ref(false);

    const replyLoading = ref(false);

    async function fetchAuthors({ page = 1, per_page = 12 } = {}) {
        authorsLoading.value = true;

        try {
            const response = await api.get('/admin/authors', {
                params: { page, per_page },
            });
            authors.value = response.data?.data ?? [];
            authorsMeta.value = response.data?.meta ?? null;
            return authors.value;
        } finally {
            authorsLoading.value = false;
        }
    }

    async function fetchOrders({ page = 1, per_page = 12 } = {}) {
        ordersLoading.value = true;

        try {
            const response = await api.get('/admin/orders', {
                params: { page, per_page },
            });
            orders.value = response.data?.data ?? [];
            ordersMeta.value = response.data?.meta ?? null;
            return orders.value;
        } finally {
            ordersLoading.value = false;
        }
    }

    async function fetchInquiries({ page = 1, per_page = 12, status = '' } = {}) {
        inquiriesLoading.value = true;

        try {
            const params = { page, per_page };
            if (status && status.trim() !== '') {
                params.status = status.trim();
            }

            const response = await api.get('/admin/inquiries', { params });
            inquiries.value = response.data?.data ?? [];
            inquiriesMeta.value = response.data?.meta ?? null;
            return inquiries.value;
        } finally {
            inquiriesLoading.value = false;
        }
    }

    async function replyToInquiry(inquiryToken, replyMessage) {
        replyLoading.value = true;

        try {
            const response = await api.post(
                `/admin/inquiries/${encodeURIComponent(inquiryToken)}/reply`,
                {
                    reply_message: replyMessage,
                },
            );
            const updated = response.data?.data ?? null;

            if (updated) {
                inquiries.value = inquiries.value.map((inquiry) =>
                    inquiry.public_token === updated.public_token ? updated : inquiry,
                );
            }

            return updated;
        } finally {
            replyLoading.value = false;
        }
    }

    async function fetchSubscribers({ page = 1, per_page = 12 } = {}) {
        subscribersLoading.value = true;

        try {
            const response = await api.get('/admin/subscribers', {
                params: { page, per_page },
            });
            subscribers.value = response.data?.data ?? [];
            subscribersMeta.value = response.data?.meta ?? null;
            return subscribers.value;
        } finally {
            subscribersLoading.value = false;
        }
    }

    function sortGenres(list) {
        return [...list].sort(
            (a, b) => String(a.name ?? '').localeCompare(String(b.name ?? '')) || Number(a.id) - Number(b.id),
        );
    }

    async function fetchGenres({ page = null, per_page = null } = {}) {
        genresLoading.value = true;

        try {
            const requestConfig =
                page !== null || per_page !== null
                    ? { params: { page: page ?? 1, per_page: per_page ?? 12 } }
                    : undefined;
            const response = await api.get('/admin/genres', requestConfig);
            genres.value = response.data?.data ?? [];
            genresMeta.value = response.data?.meta ?? null;
            return genres.value;
        } finally {
            genresLoading.value = false;
        }
    }

    async function createGenre(payload) {
        const response = await api.post('/admin/genres', payload);
        const created = response.data?.data ?? null;

        if (created) {
            genres.value = sortGenres([
                ...genres.value,
                { books_count: created.books_count ?? 0, ...created },
            ]);
        }

        return created;
    }

    async function updateGenre(genreId, payload) {
        const response = await api.patch(
            `/admin/genres/${encodeURIComponent(genreId)}`,
            payload,
        );
        const updated = response.data?.data ?? null;

        if (updated) {
            genres.value = sortGenres(
                genres.value.map((genre) =>
                    genre.id === updated.id
                        ? {
                              ...genre,
                              ...updated,
                              books_count: updated.books_count ?? genre.books_count ?? 0,
                          }
                        : genre,
                ),
            );
        }

        return updated;
    }

    async function deleteGenre(genreId) {
        await api.delete(`/admin/genres/${encodeURIComponent(genreId)}`);
        genres.value = genres.value.filter((genre) => genre.id !== genreId);
    }

    async function fetchCampaignAnalytics(filters = {}) {
        campaignAnalyticsLoading.value = true;

        try {
            const response = await api.get('/admin/campaigns/analytics', {
                params: buildCampaignAnalyticsParams(filters),
            });
            campaignAnalytics.value = response.data?.data ?? null;
            return campaignAnalytics.value;
        } finally {
            campaignAnalyticsLoading.value = false;
        }
    }

    async function fetchCampaigns({ page = 1, per_page = 12, run_type = '' } = {}) {
        campaignsLoading.value = true;

        try {
            const params = { page, per_page };
            if (run_type === 'daily' || run_type === 'test') {
                params.run_type = run_type;
            }

            const response = await api.get('/admin/campaigns', { params });
            campaigns.value = response.data?.data ?? [];
            campaignsMeta.value = response.data?.meta ?? null;
            return campaigns.value;
        } finally {
            campaignsLoading.value = false;
        }
    }

    async function fetchCampaignDeliveries(
        campaignToken,
        { page = 1, per_page = 12, status = '', engagement = '', search = '' } = {},
    ) {
        campaignDeliveriesLoading.value = true;

        try {
            const params = { page, per_page };
            if (status && status.trim() !== '') {
                params.status = status.trim();
            }
            if (engagement && engagement.trim() !== '') {
                params.engagement = engagement.trim();
            }
            if (search && search.trim() !== '') {
                params.search = search.trim();
            }

            const response = await api.get(
                `/admin/campaigns/${encodeURIComponent(campaignToken)}/deliveries`,
                { params },
            );
            campaignDeliveries.value = response.data?.data ?? [];
            campaignDeliveriesMeta.value = response.data?.meta ?? null;
            return campaignDeliveries.value;
        } finally {
            campaignDeliveriesLoading.value = false;
        }
    }

    async function runTestCampaign(payload) {
        campaignRunLoading.value = true;

        try {
            const response = await api.post('/admin/campaigns/run', payload);
            const created = response.data?.data ?? null;

            if (created) {
                campaigns.value = [
                    created,
                    ...campaigns.value.filter(
                        (campaign) => campaign.public_token !== created.public_token,
                    ),
                ];
            }

            return created;
        } finally {
            campaignRunLoading.value = false;
        }
    }

    async function retryFailedCampaignDeliveries(campaignToken) {
        campaignRetryLoading.value = true;

        try {
            const response = await api.post(
                `/admin/campaigns/${encodeURIComponent(campaignToken)}/retry-failed`,
            );
            const result = response.data?.data ?? null;
            const updatedCampaign = result?.campaign ?? null;

            if (updatedCampaign) {
                campaigns.value = campaigns.value.map((campaign) =>
                    campaign.public_token === updatedCampaign.public_token
                        ? updatedCampaign
                        : campaign,
                );
            }

            return result;
        } finally {
            campaignRetryLoading.value = false;
        }
    }

    async function fetchNotifications({ page = 1, per_page = 12, unread_only = false } = {}) {
        notificationsLoading.value = true;

        try {
            const params = { page, per_page };
            if (unread_only) {
                params.unread_only = 1;
            }

            const response = await api.get('/admin/notifications', { params });
            notifications.value = response.data?.data ?? [];
            notificationsMeta.value = response.data?.meta ?? null;
            notificationsUnreadCount.value = Number(response.data?.meta?.unread_count ?? 0);
            return notifications.value;
        } finally {
            notificationsLoading.value = false;
        }
    }

    async function markNotificationRead(notificationToken) {
        const response = await api.post(
            `/admin/notifications/${encodeURIComponent(notificationToken)}/read`,
        );
        const updated = response.data?.data ?? null;

        if (updated) {
            notifications.value = notifications.value.map((item) =>
                item.public_token === updated.public_token ? updated : item,
            );
        }

        if (response.data?.meta?.unread_count !== undefined) {
            notificationsUnreadCount.value = Number(response.data.meta.unread_count);
        } else {
            notificationsUnreadCount.value = notifications.value.filter(
                (item) => !item.read_at,
            ).length;
        }

        return updated;
    }

    async function downloadCampaignCsv(urlPath, filename, params = {}) {
        const response = await api.get(urlPath, {
            params,
            responseType: 'blob',
        });

        const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8;' });
        const objectUrl = window.URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = objectUrl;
        link.setAttribute('download', filename);
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.URL.revokeObjectURL(objectUrl);
    }

    return {
        authors,
        authorsMeta,
        authorsLoading,
        orders,
        ordersMeta,
        ordersLoading,
        inquiries,
        inquiriesMeta,
        inquiriesLoading,
        subscribers,
        subscribersMeta,
        subscribersLoading,
        genres,
        genresMeta,
        genresLoading,
        campaignAnalytics,
        campaignAnalyticsLoading,
        campaigns,
        campaignsMeta,
        campaignsLoading,
        campaignDeliveries,
        campaignDeliveriesMeta,
        campaignDeliveriesLoading,
        campaignRunLoading,
        campaignRetryLoading,
        notifications,
        notificationsMeta,
        notificationsUnreadCount,
        notificationsLoading,
        replyLoading,
        fetchAuthors,
        fetchOrders,
        fetchInquiries,
        replyToInquiry,
        fetchSubscribers,
        fetchGenres,
        createGenre,
        updateGenre,
        deleteGenre,
        fetchCampaignAnalytics,
        fetchCampaigns,
        fetchCampaignDeliveries,
        runTestCampaign,
        retryFailedCampaignDeliveries,
        fetchNotifications,
        markNotificationRead,
        downloadCampaignCsv,
    };
});
