<?php

declare(strict_types=1);

namespace App\Console\Commands;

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

/**
 * PVit go-live checklist, on the lab account only (PVIT_LAB=true): KYC, then
 * a REST charge of a test mobile money account. PVit support (2026-12-18): in
 * sandbox the payment link creates no transaction, so the tests go through
 * the REST API; the production checkout stays on the link.
 *
 * The pending payment is tied to no folder or quote, so the real webhook and
 * settlement loop runs without any record ending up paid. The phone number
 * is masked and the holder's name never logged; the console shows both.
 */
final class PvitSandboxPayment extends Command
{
    /** Seconds between two looks at the payment while waiting for the result. */
    private const POLL_SECONDS = 10;

    protected $signature = 'pvit:sandbox-payment
        {amount : Montant en XAF (lab : moins de 1 000 réussit, plus de 1 000 échoue)}
        {msisdn : Numéro mobile money gabonais, 9 chiffres (ex. 074111111)}
        {--operator=AIRTEL_MONEY : Code opérateur PVit}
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
        $this->info("KYC : titulaire « {$holder} » ({$operator}).");
        Log::info('PVit sandbox: KYC answered', ['msisdn' => $masked, 'operator' => $operator]);

        $payment = $payments->createSandboxPending('RS' . Str::upper(Str::random(14)), $amount);

        try {
            $answer = $client->initiateRestPayment($payment->reference, $amount, $msisdn, $operator);
        } catch (PvitException $e) {
            $settlement->expire($payment); // never reached PVit as a transaction: closed, not left pending

            return $this->failed('REST', $e, $masked, $payment->reference);
        }

        Log::info('PVit sandbox: REST charge accepted', ['reference' => $payment->reference, 'amount' => $amount, 'msisdn' => $masked, 'status' => $answer['status']]);
        $this->line(sprintf('Paiement %s : %s (PVit %s) — %s', $payment->reference, $answer['status'], $answer['reference_id'] ?? '—', $answer['message'] ?? ''));

        $this->report($this->waitForResult($payment, $settlement, $wait), $wait);

        return self::SUCCESS;
    }

    /** @return array{amount: int, msisdn: string, operator: string, wait: int}|null */
    private function validatedInput(): ?array
    {
        $validator = Validator::make([
            'amount' => $this->argument('amount'),
            'msisdn' => $this->argument('msisdn'),
            'operator' => $this->option('operator'),
            'wait' => $this->option('wait'),
        ], [
            'amount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'msisdn' => ['required', 'regex:/\A0[67]\d{7}\z/'],
            'operator' => ['required', 'regex:/\A[A-Z][A-Z_]{2,31}\z/'],
            'wait' => ['required', 'integer', 'min:0', 'max:600'],
        ], [
            'msisdn.regex' => 'Le numéro doit être un mobile gabonais de 9 chiffres commençant par 06 ou 07.',
            'operator.regex' => "L'opérateur doit être un code PVit, par exemple AIRTEL_MONEY.",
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
            'operator' => (string) $data['operator'],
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

    private function failed(string $step, PvitException $e, string $masked, ?string $reference = null): int
    {
        Log::warning("PVit sandbox: {$step} failed", ['reference' => $reference, 'msisdn' => $masked, 'reason' => $e->reason, 'error' => $e->getMessage()]);
        $this->error("{$step} refusé par PVit ({$e->reason}) : {$e->getMessage()}");

        return self::FAILURE;
    }
}
