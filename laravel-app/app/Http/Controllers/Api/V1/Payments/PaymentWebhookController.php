<?php

namespace App\Http\Controllers\Api\V1\Payments;

use App\Http\Controllers\Controller;
use App\Payments\Exceptions\InvalidWebhookSignature;
use App\Payments\PaymentManager;
use App\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/payments/webhooks/{provider}: public, authenticated by the provider's signature.
 *
 * 2xx = applied (or a duplicate / ignored event); 400 = bad signature, never retried usefully;
 * 5xx (an exception) = the provider retries later, and the event is not marked as processed.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentManager $gateways, PaymentService $payments): JsonResponse
    {
        abort_unless($gateways->isEnabled($provider), 404);

        try {
            $payments->handleWebhook($provider, $request);
        } catch (InvalidWebhookSignature $e) {
            Log::warning('Rejected payment webhook.', ['provider' => $provider, 'reason' => $e->getMessage(), 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        return response()->json(['received' => true]);
    }
}
