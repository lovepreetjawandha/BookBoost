import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../services/api.js';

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
        replyLoading,
        fetchAuthors,
        fetchOrders,
        fetchInquiries,
        replyToInquiry,
        fetchSubscribers,
    };
});
