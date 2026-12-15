/**
 * Extract a trimmed non-empty opaque public_token string from a book-like object.
 */
function extractPublicToken(book) {
    if (typeof book?.public_token !== 'string') {
        return null;
    }

    const token = book.public_token.trim();
    return token.length > 0 ? token : null;
}

/**
 * Build the Vue Router location for a public book detail page, or null when public_token is missing.
 */
export function bookDetailRoute(book) {
    const publicToken = extractPublicToken(book);
    if (!publicToken) {
        return null;
    }

    return {
        name: 'books.show',
        params: { publicToken },
    };
}

/**
 * Build the Vue Router location for an author book edit page, or null when public_token is missing.
 */
export function authorBookEditRoute(book) {
    const publicToken = extractPublicToken(book);
    if (!publicToken) {
        return null;
    }

    return {
        name: 'author.books.edit',
        params: { publicToken },
    };
}

/**
 * Build the Vue Router location for promoting a book, omitting the query param when public_token is absent.
 */
export function authorPromoteRoute(book) {
    const publicToken = extractPublicToken(book);
    if (!publicToken) {
        return { name: 'author.promote' };
    }

    return {
        name: 'author.promote',
        query: { book: publicToken },
    };
}
