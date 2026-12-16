import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { extractCampaignDeliveryToken } from '../utils/campaignAnalytics';

const routes = [
    {
        path: '/',
        name: 'home',
        component: () => import('../views/public/HomeView.vue'),
        meta: { title: 'Editorial Book Promotion' },
    },
    {
        path: '/books',
        name: 'books.index',
        component: () => import('../views/public/CatalogView.vue'),
        meta: { title: 'Book Catalog' },
    },
    {
        path: '/books/:publicToken',
        name: 'books.show',
        component: () => import('../views/public/BookDetailView.vue'),
        meta: { title: 'Book Details' },
    },
    {
        path: '/contact',
        name: 'contact',
        component: () => import('../views/public/ContactView.vue'),
        meta: { title: 'Contact' },
    },
    {
        path: '/unsubscribe/:token',
        name: 'unsubscribe',
        component: () => import('../views/public/UnsubscribeView.vue'),
        meta: { title: 'Unsubscribe' },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('../views/auth/LoginView.vue'),
        meta: { guestOnly: true, title: 'Log in' },
    },
    {
        path: '/register',
        name: 'register',
        component: () => import('../views/auth/RegisterView.vue'),
        meta: { guestOnly: true, title: 'Register as Author' },
    },
    {
        path: '/author/dashboard',
        name: 'author.dashboard',
        component: () => import('../views/author/AuthorDashboardView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'Author Dashboard' },
    },
    {
        path: '/author/books',
        name: 'author.books',
        component: () => import('../views/author/AuthorBooksView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'My Books' },
    },
    {
        path: '/author/books/create',
        name: 'author.books.create',
        component: () => import('../views/author/AuthorBookFormView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'Add Book' },
    },
    {
        path: '/author/books/:publicToken/edit',
        name: 'author.books.edit',
        component: () => import('../views/author/AuthorBookFormView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'Edit Book' },
    },
    {
        path: '/author/promote',
        name: 'author.promote',
        component: () => import('../views/author/AuthorPromoteView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'Promote a Book' },
    },
    {
        path: '/author/promotions',
        name: 'author.promotions',
        component: () => import('../views/author/AuthorPromotionsView.vue'),
        meta: { requiresAuth: true, role: 'author', title: 'Promotion Orders' },
    },
    {
        path: '/admin',
        name: 'admin.dashboard',
        component: () => import('../views/admin/AdminDashboardView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Admin Overview' },
    },
    {
        path: '/admin/authors',
        name: 'admin.authors',
        component: () => import('../views/admin/AdminAuthorsView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Authors' },
    },
    {
        path: '/admin/orders',
        name: 'admin.orders',
        component: () => import('../views/admin/AdminOrdersView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Promotion Orders' },
    },
    {
        path: '/admin/inquiries',
        name: 'admin.inquiries',
        component: () => import('../views/admin/AdminInquiriesView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Contact Inquiries' },
    },
    {
        path: '/admin/subscribers',
        name: 'admin.subscribers',
        component: () => import('../views/admin/AdminSubscribersView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Newsletter Subscribers' },
    },
    {
        path: '/admin/genres',
        name: 'admin.genres',
        component: () => import('../views/admin/AdminGenresView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Genres' },
    },
    {
        path: '/admin/campaigns',
        name: 'admin.campaigns',
        component: () => import('../views/admin/AdminCampaignsView.vue'),
        meta: { requiresAuth: true, role: 'admin', title: 'Campaign Analytics' },
    },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('../views/public/NotFoundView.vue'),
        meta: { title: 'Page Not Found' },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior() {
        return { top: 0 };
    },
});

router.beforeEach(async (to) => {
    const authStore = useAuthStore();

    if (!authStore.initialized) {
        await authStore.hydrate();
    }

    if (to.meta.requiresAuth && !authStore.isAuthenticated) {
        return {
            name: 'login',
            query: { redirect: to.fullPath },
        };
    }

    if (to.meta.role && authStore.role !== to.meta.role) {
        return authStore.homeRoute;
    }

    if (to.meta.guestOnly && authStore.isAuthenticated) {
        return authStore.homeRoute;
    }

    return true;
});

router.afterEach((to) => {
    const pageTitle = to.meta?.title;
    document.title = pageTitle ? `${pageTitle} — BookBoost` : 'BookBoost';

    if (typeof window !== 'undefined') {
        extractCampaignDeliveryToken(to.query, window.sessionStorage);
    }
});

export default router;
