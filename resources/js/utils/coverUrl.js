/**
 * Append the book's cover_version query parameter to its cover_url so browsers never show stale cached covers.
 */
export function resolveBookCoverUrl(book) {
    const baseUrl = typeof book?.cover_url === 'string' ? book.cover_url.trim() : '';
    if (!baseUrl) {
        return null;
    }

    const version =
        typeof book?.cover_version === 'string' ? book.cover_version.trim() : '';
    if (!version) {
        return baseUrl;
    }

    const separator = baseUrl.includes('?') ? '&' : '?';
    return `${baseUrl}${separator}v=${encodeURIComponent(version)}`;
}
