<?php

namespace App\Http\Controllers\Api\V1\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Appointment;
use App\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AppointmentPaymentController extends Controller
{
    /**
     * Start (or resume) the hosted checkout for a visit fee. Requires appointments.pay.
     */
    public function store(PaymentRequest $request, Appointment $appointment, PaymentService $payments): JsonResponse
    {
        $payment = $payments->checkout($appointment, $request->user(), $request->currency());

        return (new PaymentResource($payment))->response()->setStatusCode(
            $payment->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK
        );
    }
}
