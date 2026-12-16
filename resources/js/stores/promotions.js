import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../services/api.js';

export const usePromotionsStore = defineStore('promotions', () => {
    const plans = ref([]);
    const plansLoading = ref(false);

    const orders = ref([]);
    const ordersMeta = ref(null);
    const ordersLoading = ref(false);

    const checkoutLoading = ref(false);
    const confirmLoading = ref(false);
    const cancelLoading = ref(false);

    const eligibility = ref(null);
    const eligibilityLoading = ref(false);

    async function fetchPlans() {
        plansLoading.value = true;

        try {
            const response = await api.get('/author/promotions');
            plans.value = response.data?.data ?? [];
            return plans.value;
        } finally {
            plansLoading.value = false;
        }
    }

    async function fetchEligibility(bookToken) {
        eligibilityLoading.value = true;

        try {
            const response = await api.get(
                `/author/books/${encodeURIComponent(bookToken)}/promotion-eligibility`,
            );
            eligibility.value = response.data?.data ?? null;
            return eligibility.value;
        } finally {
            eligibilityLoading.value = false;
        }
    }

    async function fetchMyPromotions({ page = 1, per_page = 12 } = {}) {
        ordersLoading.value = true;

        try {
            const response = await api.get('/author/my-promotions', {
                params: { page, per_page },
            });
            orders.value = response.data?.data ?? [];
            ordersMeta.value = response.data?.meta ?? null;
            return orders.value;
        } finally {
            ordersLoading.value = false;
        }
    }

    async function createCheckout({ book_token, plan_id, promotion_date }) {
        checkoutLoading.value = true;

        try {
            const response = await api.post('/author/checkout', {
                book_token,
                plan_id,
                promotion_date,
            });
            return response.data?.data ?? null;
        } finally {
            checkoutLoading.value = false;
        }
    }

    async function confirmOrder(orderToken) {
        confirmLoading.value = true;

        try {
            const response = await api.post(
                `/author/orders/${encodeURIComponent(orderToken)}/confirm`,
            );
            const updatedOrder = response.data?.data ?? null;

            if (updatedOrder) {
                orders.value = orders.value.map((order) =>
                    order.public_token === updatedOrder.public_token ? updatedOrder : order,
                );
            }

            return updatedOrder;
        } finally {
            confirmLoading.value = false;
        }
    }

    async function cancelOrder(orderToken) {
        cancelLoading.value = true;

        try {
            const response = await api.post(
                `/author/orders/${encodeURIComponent(orderToken)}/cancel`,
            );
            const updatedOrder = response.data?.data ?? null;

            if (updatedOrder) {
                orders.value = orders.value.map((order) =>
                    order.public_token === updatedOrder.public_token ? updatedOrder : order,
                );
            }

            return updatedOrder;
        } finally {
            cancelLoading.value = false;
        }
    }

    return {
        plans,
        plansLoading,
        orders,
        ordersMeta,
        ordersLoading,
        checkoutLoading,
        confirmLoading,
        cancelLoading,
        eligibility,
        eligibilityLoading,
        fetchPlans,
        fetchEligibility,
        fetchMyPromotions,
        createCheckout,
        confirmOrder,
        cancelOrder,
    };
});
