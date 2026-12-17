<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PaymentReturnRequest;
use App\Services\Payments\CustomerPayments;

/**
 * Where the client lands after paying. The outcome is never read from the URL:
 * PVit cannot redirect to distinct success and failure pages, so a payment
 * still pending is confirmed server-to-server through the settlement service,
 * like the webhook. The payment is looked up among the client's own payments
 * and the entity is derived from it, never taken from the URL (audit C3).
 */
final class PaymentReturnController extends Controller
{
    public function __invoke(PaymentReturnRequest $request, CustomerPayments $payments)
    {
        $reference = $request->validated('reference');
        $payment = $payments->find((int) $request->user()->id, $reference);

        if (! $payment) {
            abort_if($reference !== null, 404);

            return redirect()->route('profil')->with('error', "Aucun paiement à afficher.");
        }

        $entity = $payment->folder ?? $payment->quote;
        abort_unless($entity, 404);
        $this->authorize('view', $entity);
        $payment = $payments->refreshStatus($payment);

        return view('payment.return', [
            'payment' => $payment,
            'folder' => $payment->folder,
            'quote' => $payment->folder ? null : $payment->quote,
            'title' => 'Paiement',
        ]);
    }
}
