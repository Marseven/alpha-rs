<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\PvitException;
use App\Models\Payment;
use App\Repositories\PaymentRepository;
use App\Services\Payments\PaymentSettlementService;
use App\Services\Payments\Pvit\PvitClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * PVit go-live checklist, on the lab account only (PVIT_LAB=true): KYC, then
 * a REST charge of a test mobile money account. PVit support (2026-12-18): in
 * sandbox the payment link creates no transaction, so the tests go through
 * the REST API; the production checkout stays on the link.
 *
 * The pending payment is tied to no folder or quote, so the real webhook and
 * settlement loop runs without any record ending up paid. PVIT_LAB is only a
 * local flag, so the amount is capped and every charge confirmed by hand. The
 * phone number is masked and no PVit body is ever logged (it may hold the
 * holder's name or number); the console shows them.
 */
final class PvitSandboxPayment extends Command
{
    /** Seconds between two looks at the payment while waiting for the result. */
    private const POLL_SECONDS = 10;

    /** The checklist needs amounts around 1 000 XAF: anything above is a mistake. */
    private const MAX_AMOUNT = 5000;

    protected $signature = 'pvit:sandbox-payment
        {amount : Montant en XAF, 5 000 au plus (lab : moins de 1 000 réussit, plus de 1 000 échoue)}
        {msisdn : Numéro mobile money gabonais, 9 chiffres (ex. 074111111)}
        {--operator=AIRTEL_MONEY : AIRTEL_MONEY ou MOOV_MONEY}
        {--wait=120 : Secondes d\'attente du résultat final (0 à 600)}';

    protected $description = 'PVit lab only: KYC then a REST test charge, to validate the PVit go-live checklist';

    public function handle(PvitClient $client, PaymentRepository $payments, PaymentSettlementService $settlement): int
    {
        if (! config('services.pvit.lab')) {
            $this->error("Refusé : PVIT_LAB doit valoir true. Cette commande ne sert qu'aux tests du compte de lab PVit.");

            return self::FAILURE;
        }

        $input = $this->validatedInput();
        if ($input === null) {
            return self::FAILURE;
        }
        ['amount' => $amount, 'msisdn' => $msisdn, 'operator' => $operator, 'wait' => $wait] = $input;
        $masked = substr($msisdn, 0, 3) . '***' . substr($msisdn, -3);

        try {
            $holder = $client->customerKyc($msisdn, $operator);
        } catch (PvitException $e) {
            return $this->failed('KYC', $e, $masked);
        }
        $this->info("KYC : titulaire « {$holder} » ({$operator->value}).");
        Log::info('PVit sandbox: KYC answered', ['msisdn' => $masked, 'operator' => $operator->value]);

        // Non-interactive runs answer no: a script can never charge by itself.
        if (! $this->confirm(sprintf('Débiter %s XAF sur %s ?', number_format($amount, 0, ',', ' '), $masked))) {
            $this->warn("Annulé : rien n'a été débité.");

            return self::FAILURE;
        }

        $payment = $payments->createSandboxPending('RS' . Str::upper(Str::random(14)), $amount, $operator);

        try {
            $answer = $client->initiateRestPayment($payment->reference, $amount, $msisdn, $operator);
        } catch (PvitException $e) {
            return $this->restFailed($e, $payment, $settlement, $masked, $wait);
        }

        Log::info('PVit sandbox: REST charge accepted', ['reference' => $payment->reference, 'amount' => $amount, 'msisdn' => $masked, 'status' => $answer['status']]);
        $this->line(sprintf('Paiement %s : %s (PVit %s) — %s', $payment->reference, $answer['status'], $this->text($answer['reference_id'] ?? null), $this->text($answer['message'] ?? null)));

        $this->report($this->waitForResult($payment, $settlement, $wait), $wait);

        return self::SUCCESS;
    }

    /**
     * PVit refused the request: no transaction, the payment is closed. A
     * timeout says nothing (PVit may have processed it): the payment stays
     * pending and its result is awaited, so nobody charges twice.
     */
    private function restFailed(PvitException $e, Payment $payment, PaymentSettlementService $settlement, string $masked, int $wait): int
    {
        if ($e->reason !== 'transport') {
            $settlement->expire($payment);

            return $this->failed('REST', $e, $masked, $payment->reference);
        }

        Log::warning('PVit sandbox: REST outcome unknown', ['reference' => $payment->reference, 'msisdn' => $masked, 'reason' => $e->reason]);
        $this->warn("Résultat inconnu : PVit n'a pas répondu ({$e->getMessage()}). Le paiement {$payment->reference} reste en attente ; ne relancez pas avant le résultat.");
        $this->report($this->waitForResult($payment, $settlement, $wait), $wait);

        return self::SUCCESS;
    }

    /** @return array{amount: int, msisdn: string, operator: PaymentMethod, wait: int}|null */
    private function validatedInput(): ?array
    {
        $validator = Validator::make([
            'amount' => $this->argument('amount'),
            'msisdn' => $this->argument('msisdn'),
            'operator' => $this->option('operator'),
            'wait' => $this->option('wait'),
        ], [
            'amount' => ['required', 'integer', 'min:1', 'max:' . self::MAX_AMOUNT],
            'msisdn' => ['required', 'regex:/\A0[67]\d{7}\z/'],
            'operator' => ['required', 'string', Rule::enum(PaymentMethod::class)->only(PaymentMethod::mobileMoney())],
            'wait' => ['required', 'integer', 'min:0', 'max:600'],
        ], [
            'msisdn.regex' => 'Le numéro doit être un mobile gabonais de 9 chiffres commençant par 06 ou 07.',
            'operator' => "L'opérateur doit être AIRTEL_MONEY ou MOOV_MONEY.",
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return null;
        }

        $data = $validator->validated();

        return [
            'amount' => (int) $data['amount'],
            'msisdn' => (string) $data['msisdn'],
            'operator' => PaymentMethod::from($data['operator']),
            'wait' => (int) $data['wait'],
        ];
    }

    /**
     * Watch the payment the webhook may settle; meanwhile ask PVit through the
     * settlement service (status API), as payments:reconcile would.
     */
    private function waitForResult(Payment $payment, PaymentSettlementService $settlement, int $wait): Payment
    {
        $this->line("Attente du résultat (au plus {$wait} s)…");

        for ($waited = 0; $waited < $wait; $waited += self::POLL_SECONDS) {
            Sleep::for(self::POLL_SECONDS)->seconds();

            if ((int) $payment->refresh()->status === PaymentStatus::Pending->value) {
                $settlement->settle($payment->reference);
            }

            if ((int) $payment->refresh()->status !== PaymentStatus::Pending->value) {
                break;
            }
        }

        return $payment;
    }

    private function report(Payment $payment, int $wait): void
    {
        $status = (int) $payment->status;
        Log::info('PVit sandbox: result', ['reference' => $payment->reference, 'status' => $status]);

        match ($status) {
            PaymentStatus::Paid->value => $this->info("Résultat : PAYÉ ({$payment->reference})."),
            PaymentStatus::Refused->value => $this->warn("Résultat : REFUSÉ ({$payment->reference})."),
            default => $this->warn("Toujours en attente après {$wait} s ({$payment->reference}) : payments:reconcile prendra le relais."),
        };
    }

    /** The body PVit sent goes to the console only: it may hold a name or a number. */
    private function failed(string $step, PvitException $e, string $masked, ?string $reference = null): int
    {
        Log::warning("PVit sandbox: {$step} failed", ['reference' => $reference, 'msisdn' => $masked, 'reason' => $e->reason, 'http_status' => $e->httpStatus]);
        $this->error("{$step} refusé par PVit ({$e->reason}) : {$e->getMessage()}");

        return self::FAILURE;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '—';
    }
}
