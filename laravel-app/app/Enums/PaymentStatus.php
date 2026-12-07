<?php

namespace App\Enums;

enum PaymentStatus: string
{
    // Checkout created, waiting for the customer / provider
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    // The checkout session ran out before the customer paid
    case Expired = 'expired';
    // Voided by the app (e.g. the order was cancelled before payment)
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    // Money was captured for something already paid (or cancelled): refund it in the provider's dashboard
    case NeedsRefund = 'needs_refund';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
