<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'uuid', 'tenant_id', 'payable_type', 'payable_id', 'provider', 'provider_reference', 'provider_payment_id',
    'status', 'amount_cents', 'currency', 'base_amount_cents', 'base_currency', 'exchange_rate',
    'checkout_url', 'expires_at', 'paid_at', 'failure_code', 'failure_message', 'initiated_by',
])]
class Payment extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_cents' => 'integer',
            'base_amount_cents' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    /**
     * Pending with a checkout the customer can still complete.
     */
    public function isOpen(): bool
    {
        return $this->status === PaymentStatus::Pending
            && $this->checkout_url !== null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
