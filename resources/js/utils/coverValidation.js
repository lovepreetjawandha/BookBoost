export const MAX_COVER_BYTES = 2 * 1024 * 1024;

export const ALLOWED_COVER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif'];

export const ALLOWED_COVER_MIMES = [
    'image/jpeg',
    'image/pjpeg',
    'image/png',
    'image/x-png',
    'image/webp',
    'image/gif',
    'image/bmp',
    'image/x-ms-bmp',
    'image/x-bmp',
    'image/avif',
];

export const ALLOWED_COVER_FORMATS_LABEL = 'JPG, JPEG, PNG, WebP, GIF, BMP, or AVIF';

export const COVER_FILE_ACCEPT =
    'image/jpeg,image/png,image/webp,image/gif,image/bmp,image/avif,.jpg,.jpeg,.png,.webp,.gif,.bmp,.avif';

export const ALLOWED_COVER_FORMAT_ERROR =
    `Please use an allowed image format only (${ALLOWED_COVER_FORMATS_LABEL}).`;

export const COVER_SIZE_ERROR = 'Cover image must be 2 MB or smaller.';

/**
 * Extract the lowercase file extension from a filename, or an empty string if absent.
 */
function extractExtension(filename) {
    if (typeof filename !== 'string') {
        return '';
    }

    const trimmed = filename.trim();
    const lastDot = trimmed.lastIndexOf('.');
    if (lastDot <= 0 || lastDot === trimmed.length - 1) {
        return '';
    }

    return trimmed.slice(lastDot + 1).toLowerCase();
}

/**
 * Validate a selected cover image file for allowed raster formats and max file size before upload.
 */
export function validateCoverFile(file) {
    if (!file) {
        return { valid: true, error: '' };
    }

    const extension = extractExtension(file.name);
    const mime = typeof file.type === 'string' ? file.type.trim().toLowerCase() : '';

    const hasValidExtension = extension !== '' && ALLOWED_COVER_EXTENSIONS.includes(extension);
    const hasValidMime = mime !== '' && ALLOWED_COVER_MIMES.includes(mime);

    // Reject if a declared extension is disallowed, a declared MIME is disallowed, or both are missing/unrecognized.
    if (
        (extension !== '' && !hasValidExtension) ||
        (mime !== '' && !hasValidMime) ||
        (mime === '' && !hasValidExtension)
    ) {
        return { valid: false, error: ALLOWED_COVER_FORMAT_ERROR };
    }

    if (typeof file.size === 'number' && file.size > MAX_COVER_BYTES) {
        return { valid: false, error: COVER_SIZE_ERROR };
    }

    return { valid: true, error: '' };
}
