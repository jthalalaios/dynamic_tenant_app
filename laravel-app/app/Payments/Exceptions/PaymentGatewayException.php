<?php

namespace App\Payments\Exceptions;

use RuntimeException;

/**
 * The provider refused or failed a request. Messages carry no credentials.
 */
class PaymentGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $providerCode = null)
    {
        parent::__construct($message);
    }
}
