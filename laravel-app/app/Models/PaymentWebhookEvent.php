<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Provider events already applied (idempotency of webhook deliveries). Platform-wide.
 */
class PaymentWebhookEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
