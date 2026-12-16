<?php

namespace App\Exceptions;

/**
 * Raised when Brevo rejects a recipient address (400 invalid, blocked, or blacklisted email).
 */
class BrevoRecipientBounceException extends BrevoDeliveryException {}
