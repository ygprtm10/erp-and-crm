<?php

declare(strict_types=1);

namespace Modules\Platform\Exceptions;

use DomainException;

/**
 * Thrown when an incoming Platform Midtrans webhook fails SHA-512 signature verification.
 */
class InvalidMidtransSignatureException extends DomainException {}

