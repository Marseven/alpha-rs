<?php

namespace App\Http\Controllers;

use App\Http\Requests\StartPaymentRequest;
use App\Services\Payments\PaymentGateway;
use App\Models\Country;
use Illuminate\Http\Request;
use App\Models\Quote;
use App\Models\Service;
use App\Models\Town;
use App\Models\User;
use App\Services\QuoteDeletionService;
use App\Services\QuoteNotifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;

class QuoteController extends Controller
{
    public function index()
    {
        $user = User::find(Auth::user()->id);
        $user->load(['quotes']);
        return view(
            'quote.list',
            [
                'quotes' => $user->quotes,
                'title' => 'Devis'
            ]
        );
    }

    public function add($type = null, $id = null)
    {
        $services = Service::all();
        $countries = Country::all();

        $service_check = false;
        $country_check = false;

        if ($type == "town") {
            $town = Town::find($id);
            $country_check = Country::find($town->country_id);
        } elseif ($type == "service") {
            $service_check = Service::find($id);
        }

        return view(
            'quote.add',
            [
                'services' => $services,
                'countries' => $countries,
                'service_check' => $service_check,
                'country_check' => $country_check,
                'title' => 'Devis'
            ]
        );
    }

    public function create(\App\Http\Requests\StoreQuoteRequest $request)
    {

        $quote = new Quote();

        $quote->reference = $this->str_random(8);

        $quote->lastname = $request->lastname;

        $quote->firstname = $request->firstname;
        $quote->birthday = $request->birthday;

        $quote->gender = $request->gender;

        $quote->email = $request->email;
        $quote->phone = $request->phone;

        $quote->category = $request->category;

        if ($request->file('join_piece_passport') != null) {
            $join_piece_passport = FileController::quote_file($request->file('join_piece_passport'));
            if ($join_piece_passport['state'] == false) {
                return back()->with('error', $join_piece_passport['message']);
            }

            $quote->join_piece_passport = $join_piece_passport['url'];
        } else {
            return back()->with('error', "Veuillez joindre le dossier médicale.");
        }

        if ($request->file('join_piece_rapport') != null) {
            $join_piece_rapport = FileController::quote_file($request->file('join_piece_rapport'));
            if ($join_piece_rapport['state'] == false) {
                return back()->with('error', $join_piece_rapport['message']);
            }

            $quote->join_piece_rapport = $join_piece_rapport['url'];
        } else {
            return back()->with('error', "Veuillez joindre le dossier médicale.");
        }

        if ($request->file('join_piece_examen') != null) {
            $join_piece_exam = FileController::quote_file($request->file('join_piece_examen'));
            if ($join_piece_exam['state'] == false) {
                return back()->with('error', $join_piece_exam['message']);
            }

            $quote->join_piece_exam = $join_piece_exam['url'];
        } else {
            return back()->with('error', "Veuillez joindre le dossier médicale.");
        }


        $quote->status = STATUT_RECEIVE;

        $quote->service_id = $request->service_id;
        $quote->country_id = $request->country_id;

        if (Auth::user()) {
            $quote->user_id = auth()->user()->id;
            if ($quote->save()) {
                (new QuoteNotifier())->notifyCreated($quote);

                return back()->with('success', 'Le devis a été envoyé avec succès.');
            } else {
                return back()->with('error', 'Une erreur s\'est produite, Veuillez réessayer !');
            }
        } else {
            $email_exist = User::where('email', $request->email)->count();
            if ($email_exist > 0) {
                return back()->with('error', "Cette email exiiste déjà, connectez-vous pour faire une nouvelle demande.");
            } else {
                $user = new User();
                $user->name = $request->firstname . ' ' . $request->lastname;
                $user->email = $request->email;

                if ($user->save()) {
                    $status = Password::sendResetLink(
                        $request->only('email')
                    );

                    if ($status === Password::RESET_LINK_SENT) {
                        $quote->user_id = $user->id;
                        $quote->save();

                        (new QuoteNotifier())->notifyCreated($quote);

                        Auth::guard()->login($user);
                        return redirect('profil')->with('success', 'Le devis a été envoyé avec succès.');
                    } else {
                        return back()->with('error', 'Une erreur s\'est produite, Veuillez réessayer !');
                    }
                } else {
                    return back()->with('error', 'Une erreur s\'est produite, Veuillez réessayer !');
                }
            }
        }
    }

    public function update(Request $request, Quote $quote, QuoteDeletionService $deletion)
    {
        // Deleting is final and erases medical documents: editing is not enough.
        Controller::he_can('Quotes', $request->has('delete') ? 'del' : 'updat');

        if ($request->has('delete')) {
            return $deletion->delete($quote)
                ? back()->with('success', 'Le devis a été supprimé.')
                : back()->with('error', 'Le devis a été supprimé, mais un de ses documents n\'a pas pu être effacé du serveur.');
        } else {
            $quote->lastname = $request->lastname;

            $quote->firstname = $request->firstname;
            $quote->birthday = $request->birthday;

            $quote->genre = $request->genre;

            $quote->email = $request->email;
            $quote->phone = $request->phone;

            $quote->category = $request->category;

            $join_piece = FileController::quote_file($request->file('join_piece'));
            if ($join_piece['state'] == false) {
                return back()->with('error', $join_piece['message']);
            }

            $quote->join_piece = $join_piece['url'];
            if ($quote->save()) {
                return back()->with('success', 'Le devis a été mise à jour.');
            } else {
                return back()->with('error', 'Le devis n\'a pas été mise à jour.');
            }
        }
    }

    public function updateState(Request $request, $quote)
    {
        // Same fine-grained gate as update(): this action stores an admin devis
        // and e-mails it to the client, so it must not be reachable by an
        // admin-space operator lacking the Quotes permission.
        Controller::he_can('Quotes', 'updat');

        $request->validate([
            'status'   => 'required|in:' . implode(',', [STATUT_RECEIVE, STATUT_PENDING, STATUT_DO]),
            'response' => 'nullable|string|max:5000',
        ]);

        $quote = Quote::findOrFail($quote);
        $devis = FileController::quote_file($request->file('devis'));
        if ($devis['state'] == false) {
            return back()->with('error', $devis['message']);
        }

        $quote->devis = $devis['url'];
        $quote->status = $request->status;
        $quote->response = $request->response;
        $quote->load(['user']);
        if ($quote->save()) {
            (new QuoteNotifier())->notifyStatusChanged($quote);

            return back()->with('success', "Le status du devis a bien été mis à jour !");
        } else {
            return back()->with('error', "Une erreur s'est produite.");
        }
    }

    /**
     * Signed "magic access" link from the devis e-mail. A guest request creates
     * an account with NO password (only a reset link is sent), so the client
     * could not reach the "voir et payer" page — it asked for a password they
     * never set. The 'signed' middleware proves the URL was issued by us and is
     * not expired (same trust model as a password-reset link), so we can log the
     * quote owner in and land them straight on their devis (view / download / pay).
     */
    public function access(Quote $quote)
    {
        if ($quote->user) {
            Auth::login($quote->user);
        }

        return redirect('/quote/payment/' . $quote->id);
    }

    /** StartPaymentRequest checks the "pay" policy. */
    public function pay(StartPaymentRequest $request, Quote $quote, PaymentGateway $gateway)
    {
        $result = $gateway->initiate('quote', $quote, $request->operator());

        return $result->ok
            ? redirect()->away($result->link)
            : back()->with('error', "Le paiement n'a pas pu être lancé, veuillez réessayer plus tard.");
    }

    public function payment(Quote $quote, PaymentGateway $gateway)
    {
        $this->authorize('view', $quote);

        $service = Service::find($quote->service_id);
        return view(
            'quote.pay',
            [
                'quote' => $quote,
                'service' => $service,
                // Display the EXACT amount that will be charged (same source the
                // gateway and the webhook use), never the service price — the two
                // differ for a quote (flat fee) and used to show 1 000 / bill 50 000.
                'amount' => \App\Services\PaymentAmountResolver::for('quote', $quote),
                'operators' => $gateway->operators(),
                'title' => 'Paiement'
            ]
        );
    }
}
