<?php

namespace App\Exceptions;

/**
 * Raised on permanent Brevo configuration, auth, or endpoint errors (401, 403, 404, missing API key).
 */
class BrevoPermanentException extends BrevoDeliveryException {}
