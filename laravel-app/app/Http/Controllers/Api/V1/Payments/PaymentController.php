<?php

namespace App\Http\Controllers\Api\V1\Payments;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;

class PaymentController extends Controller
{
    /**
     * A payment of the caller's workspace, by UUID: the frontend polls it after returning
     * from the provider's checkout, until the webhook has settled it.
     */
    public function show(Payment $payment): PaymentResource
    {
        return new PaymentResource($payment);
    }
}
