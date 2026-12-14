import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../services/api';

export const usePromotionsStore = defineStore('promotions', () => {
    const plans = ref([]);
    const plansLoading = ref(false);

    const orders = ref([]);
    const ordersMeta = ref(null);
    const ordersLoading = ref(false);

    const checkoutLoading = ref(false);
    const confirmLoading = ref(false);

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

    async function createCheckout({ book_id, plan_id, promotion_date }) {
        checkoutLoading.value = true;

        try {
            const response = await api.post('/author/checkout', {
                book_id,
                plan_id,
                promotion_date,
            });
            return response.data?.data ?? null;
        } finally {
            checkoutLoading.value = false;
        }
    }

    async function confirmOrder(orderId) {
        confirmLoading.value = true;

        try {
            const response = await api.post(`/author/orders/${orderId}/confirm`);
            const updatedOrder = response.data?.data ?? null;

            if (updatedOrder) {
                orders.value = orders.value.map((order) =>
                    order.id === updatedOrder.id ? updatedOrder : order,
                );
            }

            return updatedOrder;
        } finally {
            confirmLoading.value = false;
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
        fetchPlans,
        fetchMyPromotions,
        createCheckout,
        confirmOrder,
    };
});
