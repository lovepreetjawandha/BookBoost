import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../services/api.js';

export const useBooksStore = defineStore('books', () => {
    const featuredBooks = ref([]);
    const featuredLoading = ref(false);

    const publicBooks = ref([]);
    const publicMeta = ref(null);
    const publicLoading = ref(false);

    const currentBook = ref(null);
    const currentBookLoading = ref(false);

    const authorBooks = ref([]);
    const authorMeta = ref(null);
    const authorLoading = ref(false);

    const genres = ref([]);
    const genresLoading = ref(false);

    async function fetchFeaturedBooks(search = '') {
        featuredLoading.value = true;

        try {
            const params = { featured: 1 };
            if (search && search.trim() !== '') {
                params.search = search.trim();
            }

            const response = await api.get('/public/books', { params });
            featuredBooks.value = response.data?.data ?? [];
            return featuredBooks.value;
        } finally {
            featuredLoading.value = false;
        }
    }

    async function fetchPublicBooks({ page = 1, per_page = 12, search = '' } = {}) {
        publicLoading.value = true;

        try {
            const params = { page, per_page };
            if (search && search.trim() !== '') {
                params.search = search.trim();
            }

            const response = await api.get('/public/books', { params });
            publicBooks.value = response.data?.data ?? [];
            publicMeta.value = response.data?.meta ?? null;
            return publicBooks.value;
        } finally {
            publicLoading.value = false;
        }
    }

    async function fetchPublicBook(publicToken) {
        currentBookLoading.value = true;

        try {
            const response = await api.get(`/public/books/${encodeURIComponent(publicToken)}`);
            currentBook.value = response.data?.data ?? null;
            return currentBook.value;
        } finally {
            currentBookLoading.value = false;
        }
    }

    async function fetchAuthorGenres() {
        genresLoading.value = true;

        try {
            const response = await api.get('/author/genres');
            genres.value = response.data?.data ?? [];
            return genres.value;
        } finally {
            genresLoading.value = false;
        }
    }

    async function fetchAuthorBooks({ page = 1, per_page = 12 } = {}) {
        authorLoading.value = true;

        try {
            const response = await api.get('/author/books', {
                params: { page, per_page },
            });
            authorBooks.value = response.data?.data ?? [];
            authorMeta.value = response.data?.meta ?? null;
            return authorBooks.value;
        } finally {
            authorLoading.value = false;
        }
    }

    async function fetchAuthorBook(publicToken) {
        currentBookLoading.value = true;

        try {
            const response = await api.get(`/author/books/${encodeURIComponent(publicToken)}`);
            currentBook.value = response.data?.data ?? null;
            return currentBook.value;
        } finally {
            currentBookLoading.value = false;
        }
    }

    async function createAuthorBook(formData) {
        const response = await api.post('/author/books', formData);
        const created = response.data?.data ?? null;

        if (created) {
            authorBooks.value = [created, ...authorBooks.value];
        }

        return created;
    }

    async function updateAuthorBook(publicToken, payload) {
        let response;
        const encodedToken = encodeURIComponent(publicToken);

        if (payload instanceof FormData) {
            if (!payload.has('_method')) {
                payload.append('_method', 'PUT');
            }
            response = await api.post(`/author/books/${encodedToken}`, payload);
        } else {
            response = await api.put(`/author/books/${encodedToken}`, payload);
        }

        const updated = response.data?.data ?? null;

        if (updated) {
            authorBooks.value = authorBooks.value.map((book) =>
                book.public_token === updated.public_token ? updated : book,
            );

            if (currentBook.value?.public_token === updated.public_token) {
                currentBook.value = updated;
            }
        }

        return updated;
    }

    async function deleteAuthorBook(publicToken) {
        await api.delete(`/author/books/${encodeURIComponent(publicToken)}`);
        authorBooks.value = authorBooks.value.filter(
            (book) => book.public_token !== publicToken,
        );

        if (currentBook.value?.public_token === publicToken) {
            currentBook.value = null;
        }
    }

    return {
        featuredBooks,
        featuredLoading,
        publicBooks,
        publicMeta,
        publicLoading,
        currentBook,
        currentBookLoading,
        authorBooks,
        authorMeta,
        authorLoading,
        genres,
        genresLoading,
        fetchFeaturedBooks,
        fetchPublicBooks,
        fetchPublicBook,
        fetchAuthorGenres,
        fetchAuthorBooks,
        fetchAuthorBook,
        createAuthorBook,
        updateAuthorBook,
        deleteAuthorBook,
    };
});
