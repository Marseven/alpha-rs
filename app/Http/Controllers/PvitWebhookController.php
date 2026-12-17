<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PvitNotificationRequest;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * PVit status notification. The settlement service confirms the payment with
 * the PVit status API before anything changes: the payload alone never
 * credits anything.
 *
 * PVit requires an HTTP 200 echoing the transactionId and code it sent (never
 * hard-coded), or it marks the notification as failed and a lab simulation is
 * not complete (docs.mypvit.pro/fr/webhooks/status). The answer is therefore
 * the same whatever the outcome, which only goes to the log; a payment left
 * pending is checked again by payments:reconcile.
 */
final class PvitWebhookController extends Controller
{
    public function __invoke(PvitNotificationRequest $request, PaymentSettlementService $settlement): JsonResponse
    {
        $outcome = $settlement->settle(
            $request->validated('merchantReferenceId'),
            $request->validated('transactionId'),
        );

        Log::info('PVit webhook settled', [
            'merchant_reference_id' => $request->validated('merchantReferenceId'),
            'outcome' => $outcome->value,
        ]);

        return response()->json([
            'transactionId' => $request->input('transactionId'),
            'responseCode' => $request->input('code'),
        ]);
    }
}
