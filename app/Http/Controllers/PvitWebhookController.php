<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SettlementOutcome;
use App\Http\Requests\PvitNotificationRequest;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Http\JsonResponse;

/**
 * PVit status notification. The settlement service confirms the payment with
 * the PVit status API before anything changes; PVit requires an HTTP 200 that
 * echoes the transactionId and code it sent (never hard-coded).
 */
final class PvitWebhookController extends Controller
{
    public function __invoke(PvitNotificationRequest $request, PaymentSettlementService $settlement): JsonResponse
    {
        $outcome = $settlement->settle(
            $request->validated('merchantReferenceId'),
            $request->validated('transactionId'),
        );

        return match ($outcome) {
            SettlementOutcome::Paid,
            SettlementOutcome::AlreadySettled,
            SettlementOutcome::Declined => response()->json([
                'transactionId' => $request->input('transactionId'),
                'responseCode' => $request->input('code'),
            ]),
            SettlementOutcome::UnknownReference => response()->json(['message' => 'Unknown reference'], 404),
            // Not confirmed yet: PVit may retry, payments:reconcile will in any case.
            SettlementOutcome::NotConfirmed,
            SettlementOutcome::ProviderUnavailable => response()->json(['message' => 'Not confirmed'], 503),
            SettlementOutcome::AmountMismatch => response()->json(['message' => 'Amount mismatch'], 422),
            SettlementOutcome::InvalidState => response()->json(['message' => 'Invalid state'], 409),
        };
    }
}
