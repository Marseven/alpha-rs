<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PaymentReturnRequest;
use App\Repositories\PaymentRepository;

/**
 * Where the PSP sends the client back after paying. It only DISPLAYS the state
 * written by the confirmed webhook; it never changes a payment, a quote or a
 * folder (audit C3). The payment is looked up among the client's own payments
 * and the entity is derived from it, never taken from the URL.
 */
final class PaymentReturnController extends Controller
{
    public function __invoke(PaymentReturnRequest $request, PaymentRepository $payments)
    {
        $reference = $request->validated('reference');
        $payment = $payments->findForCustomer((int) $request->user()->id, $reference);

        if (! $payment) {
            abort_if($reference !== null, 404);

            return redirect()->route('profil')->with('error', "Aucun paiement à afficher.");
        }

        $entity = $payment->folder ?? $payment->quote;
        abort_unless($entity, 404);
        $this->authorize('view', $entity);

        return view('payment.return', [
            'payment' => $payment,
            'folder' => $payment->folder,
            'quote' => $payment->folder ? null : $payment->quote,
            'issue' => $request->validated('issue'),
            'title' => 'Paiement',
        ]);
    }
}
