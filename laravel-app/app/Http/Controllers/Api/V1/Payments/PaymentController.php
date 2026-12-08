<?php

namespace App\Http\Controllers\Api\V1\Payments;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PaymentController extends Controller
{
    /** Staff who see orders or visits may follow any payment of the workspace */
    private const STAFF_PERMISSIONS = ['orders.view', 'appointments.view'];

    /**
     * A payment of the caller's workspace, by UUID: the frontend polls it after returning
     * from the provider's checkout, until the webhook has settled it. Customers (shop.cart)
     * only see the payments they started themselves.
     */
    public function show(Request $request, Payment $payment): PaymentResource
    {
        $user = $request->user();

        if (! $user->hasAnyPermission(self::STAFF_PERMISSIONS) && (int) $payment->initiated_by !== $user->id) {
            throw new NotFoundHttpException(__('messages.not_found'), (new ModelNotFoundException)->setModel(Payment::class, [$payment->getKey()]));
        }

        return new PaymentResource($payment);
    }
}
