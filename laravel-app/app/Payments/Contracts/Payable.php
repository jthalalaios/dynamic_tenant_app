<?php

namespace App\Payments\Contracts;

use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Something a customer can pay for through a payment gateway (an order, a visit fee).
 * Implemented by Eloquent models together with the HasPayments trait.
 */
interface Payable
{
    /** Amount due, in minor units of paymentCurrency() */
    public function paymentAmount(): int;

    public function paymentCurrency(): string;

    /** Shown to the customer on the provider's checkout page */
    public function paymentDescription(): string;

    public function paymentCustomerEmail(): ?string;

    /** Frontend path the customer returns to after checkout, e.g. "/market/orders" */
    public function paymentReturnPath(): string;

    /** Whether a new checkout may be started now */
    public function canAcceptPayment(): bool;

    /**
     * Apply a captured payment. Runs inside the webhook's transaction with this row locked.
     * Returns false when the payable can no longer take it (already paid, cancelled): the
     * payment is then flagged for refund instead.
     */
    public function markPaid(Payment $payment): bool;

    /**
     * @return MorphMany<Payment, $this>
     */
    public function payments(): MorphMany;

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo;
}
