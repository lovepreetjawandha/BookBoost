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

    const genres = ref([]);
    const genresMeta = ref(null);
    const genresLoading = ref(false);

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

    async function fetchGenres() {
        genresLoading.value = true;

        try {
            const response = await api.get('/admin/genres');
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
    };
});
