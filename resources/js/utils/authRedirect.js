/**
 * Resolve a safe post-authentication navigation target, ensuring any redirect query
 * stays internal and matches the authenticated user's role.
 */
export function resolvePostAuthTarget(router, rawRedirect, userRole, fallbackRoute) {
    if (typeof rawRedirect !== 'string') {
        return fallbackRoute;
    }

    const candidate = rawRedirect.trim();
    if (
        !candidate.startsWith('/') ||
        candidate.startsWith('//') ||
        candidate.startsWith('/\\') ||
        candidate.includes('://')
    ) {
        return fallbackRoute;
    }

    const resolved = router.resolve(candidate);

    if (
        !resolved ||
        resolved.name === 'not-found' ||
        resolved.meta?.guestOnly
    ) {
        return fallbackRoute;
    }

    const requiredRole = resolved.meta?.role;
    if (requiredRole && requiredRole !== userRole) {
        return fallbackRoute;
    }

    return candidate;
}
