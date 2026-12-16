<?php

namespace App\Exceptions;

/**
 * Raised on temporary Brevo delivery errors (429, 5xx, or connection timeouts) safe to retry.
 */
class BrevoTransientException extends BrevoDeliveryException {}
