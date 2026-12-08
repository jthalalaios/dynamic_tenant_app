<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Payments\Contracts\Payable;
use App\Payments\HasPayments;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'number', 'customer_name', 'customer_email', 'status', 'total_cents', 'currency',
    'base_currency', 'base_total_cents', 'exchange_rate', 'placed_by', 'customer_id', 'paid_at',
])]
class Order extends Model implements Payable
{
    use BelongsToTenant, HasPayments, SoftDeletes;

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'total_cents' => 'integer',
            'base_total_cents' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function paymentAmount(): int
    {
        return $this->total_cents;
    }

    public function paymentCurrency(): string
    {
        return $this->currency;
    }

    public function paymentDescription(): string
    {
        return __('messages.payment_description_order', ['number' => $this->number]);
    }

    public function paymentCustomerEmail(): ?string
    {
        return $this->customer_email;
    }

    public function paymentReturnPath(): string
    {
        return '/market/orders';
    }

    public function canAcceptPayment(): bool
    {
        return $this->status === OrderStatus::Pending && $this->paid_at === null && $this->total_cents > 0;
    }

    public function markPaid(Payment $payment): bool
    {
        if ($this->paid_at !== null || $this->status !== OrderStatus::Pending) {
            return false;
        }

        $this->forceFill(['status' => OrderStatus::Paid, 'paid_at' => $payment->paid_at ?? now()])->save();

        return true;
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by');
    }

    /**
     * The account the order was bought by (storefront checkout); null for orders staff placed.
     *
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }
}
