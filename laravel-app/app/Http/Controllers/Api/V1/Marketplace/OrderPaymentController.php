<?php

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class OrderPaymentController extends Controller
{
    /**
     * Start (or resume) the hosted checkout for a pending order. Requires orders.pay.
     */
    public function store(PaymentRequest $request, Order $order, PaymentService $payments): JsonResponse
    {
        $payment = $payments->checkout($order, $request->user(), $request->currency());

        return (new PaymentResource($payment))->response()->setStatusCode(
            $payment->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK
        );
    }
}
