<?php

declare(strict_types=1);

namespace App\Services\Payments\Pvit;

use App\DTOs\PvitPaymentLink;
use App\Enums\PaymentMethod;
use App\Exceptions\PvitException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTP client for the PVit API v2 (docs.mypvit.pro).
 *
 * Every call is authenticated by an X-Secret key that PVit issues for one hour
 * through the Renew Secret API, one key per operation account (PvitAccounts).
 * The key is cached encrypted, renewed five minutes before it expires, and
 * renewed once more if PVit answers 401.
 * Neither the key nor the rotation password is ever logged or put in a URL.
 */
final class PvitClient
{
    /** Seconds to wait for PVit (explicit, never the framework default). */
    private const TIMEOUT = 20;

    private const CONNECT_TIMEOUT = 10;

    /** Followed by a hash of the account code: each account has its own key. */
    private const SECRET_CACHE_PREFIX = 'pvit:secret:';

    /** Renew the key this many seconds before PVit expires it. */
    private const SECRET_SAFETY_MARGIN = 300;

    /** A key of PVit's checkout page, as the link API may answer in "url". */
    private const CHECKOUT_KEY_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    public function __construct(private readonly PvitAccounts $accounts)
    {
    }

    /**
     * Ask PVit for a hosted page (mobile money checkout or card form) that
     * credits the account of the payment method the client chose.
     *
     * @param  string|null  $payerPhone  only for a method that requires it (PvitPhone format)
     *
     * @throws PvitException when PVit refused the request or its answer is unusable
     */
    public function createPaymentLink(string $reference, int $amount, string $product, PaymentMethod $operator, ?string $payerPhone = null): PvitPaymentLink
    {
        $this->assertConfigured([
            'base_url', 'secret_password', 'url_code_secret', 'url_code_link', 'callback_url_code',
        ]);
        $account = $this->accounts->codeFor($operator);

        $response = $this->authorized($account, fn (string $secret) => $this->http($secret)
            ->withHeaders(['X-Callback-MediaType' => 'application/json'])
            ->post('/' . $this->config('url_code_link') . '/link', [
                'amount' => $amount,
                'reference' => $reference,
                'service' => $operator->linkService(),
                'product' => $product,
                'transaction_type' => 'PAYMENT',
                'merchant_operation_account_code' => $account,
                'callback_url_code' => $this->config('callback_url_code'),
                'owner_charge' => $this->config('owner_charge'),
                'owner_charge_operator' => $this->config('owner_charge'),
            ] + $this->redirectionCodes() + ($payerPhone !== null ? ['customer_account_number' => $payerPhone] : [])));

        $answer = $response->json();
        // A decodable body is not a success: PVit answers errors in JSON too.
        $link = $response->successful() && is_array($answer) && $this->isAcceptedLink($answer, $reference)
            ? $this->linkFrom($answer['url'] ?? null)
            : null;

        if ($link === null) {
            throw PvitException::gateway('link', $response->status(), Str::limit($response->body(), 300));
        }

        return $link;
    }

    /**
     * Charge a mobile money account directly (service RESTFUL). Only the
     * sandbox command uses it: in sandbox the payment link creates no
     * transaction, while the production checkout stays on the link. The final
     * status arrives through the callback.
     *
     * @return array<string, mixed> PVit body: status (PENDING|SUCCESS), reference_id, operator, message…
     *
     * @throws PvitException
     */
    public function initiateRestPayment(string $reference, int $amount, string $msisdn, PaymentMethod $operator): array
    {
        $this->assertConfigured([
            'base_url', 'secret_password', 'url_code_secret', 'url_code_payment', 'callback_url_code',
        ]);
        $account = $this->accounts->codeFor($operator);

        $response = $this->authorized($account, fn (string $secret) => $this->http($secret)
            ->withHeaders(['X-Callback-MediaType' => 'application/json'])
            ->post('/v2/' . $this->config('url_code_payment') . '/rest', [
                'agent' => 'RELIEFSERVICES',
                'amount' => $amount,
                'product' => 'SANDBOX',
                'reference' => $reference,
                'service' => 'RESTFUL',
                'callback_url_code' => $this->config('callback_url_code'),
                'customer_account_number' => $msisdn,
                'merchant_operation_account_code' => $account,
                'transaction_type' => 'PAYMENT',
                'owner_charge' => $this->config('owner_charge'),
                'owner_charge_operator' => $this->config('owner_charge'),
                'free_info' => 'SANDBOX TEST', // PVit caps free_info at 15 characters
                'operator_code' => $operator->value,
            ]));

        $answer = $response->json();
        $status = is_array($answer) && is_string($answer['status'] ?? null) ? strtoupper($answer['status']) : null;

        if (! $response->successful() || ! in_array($status, ['PENDING', 'SUCCESS'], true)
            || ! $this->onlyHolds($answer, ['status_code', 'statusCode'], '200')
            || ! $this->onlyHolds($answer, ['merchant_reference_id', 'merchantReferenceId'], $reference)) {
            throw PvitException::gateway('rest', $response->status(), Str::limit($response->body(), 300));
        }

        return $answer;
    }

    /**
     * Name of the holder of a mobile money account (KYC API).
     *
     * @throws PvitException
     */
    public function customerKyc(string $msisdn, PaymentMethod $operator): string
    {
        $this->assertConfigured(['base_url', 'secret_password', 'url_code_secret', 'url_code_kyc']);
        $account = $this->accounts->codeFor($operator);

        $response = $this->authorized($account, fn (string $secret) => $this->http($secret)
            ->get('/v2/' . $this->config('url_code_kyc') . '/kyc', [
                'customerAccountNumber' => $msisdn,
                'operatorCode' => $operator->value,
            ]));

        $name = $response->json('data.firstname');

        if (! $response->successful() || ! is_string($name) || trim($name) === '') {
            // The holder's name lives in "data": never in an exception message.
            $safe = is_array($response->json()) ? (string) json_encode(Arr::except($response->json(), ['data'])) : '';

            throw PvitException::gateway('kyc', $response->status(), Str::limit($safe, 300));
        }

        return trim($name);
    }

    /**
     * Server-to-server status of a transaction, by our merchant reference, on
     * the account that was charged (null: payment older than the operator choice).
     *
     * @return array<string, mixed> PVit body: status (PENDING|SUCCESS|FAILED|AMBIGUOUS), amount, operator…
     *
     * @throws PvitException
     */
    public function transactionStatus(string $reference, ?PaymentMethod $operator): array
    {
        $this->assertConfigured(['base_url', 'secret_password', 'url_code_secret', 'url_code_status']);
        $account = $this->accounts->codeFor($operator);

        $response = $this->authorized($account, fn (string $secret) => $this->http($secret)
            ->get('/' . $this->config('url_code_status') . '/status', [
                'transactionId' => $reference,
                'accountOperationCode' => $account,
                'transactionOperation' => 'PAYMENT',
            ]));

        if (! $response->successful() || ! is_array($response->json())) {
            throw PvitException::gateway('status', $response->status(), Str::limit($response->body(), 300));
        }

        return $response->json();
    }

    /**
     * The link answer differs from the docs (production, 2026-12-17): keys come
     * in snake_case or camelCase, the status code as a string or a number. A
     * reference echoed back must be ours.
     *
     * @param  array<mixed>  $answer
     */
    private function isAcceptedLink(array $answer, string $reference): bool
    {
        $status = $answer['status'] ?? null;

        return is_string($status) && strtoupper($status) === 'SUCCESS'
            && $this->onlyHolds($answer, ['status_code', 'statusCode'], '200')
            && $this->onlyHolds($answer, ['merchant_reference_id', 'merchantReferenceId'], $reference);
    }

    /**
     * Each form of a field that PVit filled must hold the expected value, so
     * an empty snake_case key cannot hide a different camelCase one.
     *
     * @param  array<mixed>|mixed  $answer
     * @param  list<string>  $keys
     */
    private function onlyHolds(mixed $answer, array $keys, string $expected): bool
    {
        if (! is_array($answer)) {
            return false;
        }

        foreach ($keys as $key) {
            $value = $answer[$key] ?? null;
            if ($value !== null && $value !== '' && (! is_scalar($value) || (string) $value !== $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * "url" holds a full https URL, a key of PVit's checkout page, or one of
     * our redirect codes: lab mode answers that once it has simulated the
     * transaction itself (production, 2026-12-17). Anything else is unusable.
     */
    private function linkFrom(mixed $url): ?PvitPaymentLink
    {
        if (! is_string($url)) {
            return null;
        }

        if (in_array($url, $this->redirectionCodes(), true)) {
            return PvitPaymentLink::processedWithoutCheckout();
        }

        if (preg_match(self::CHECKOUT_KEY_PATTERN, $url) === 1) {
            $url = rtrim((string) $this->config('checkout_base_url'), '/') . '/' . $url;
        }

        return $this->isCheckoutUrl($url) ? PvitPaymentLink::checkout($url) : null;
    }

    /** https only, and no credentials before the host (https://a@evil.example opens evil.example). */
    private function isCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);

        return str_starts_with($url, 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts) && ! isset($parts['user']) && ! isset($parts['pass']);
    }

    /**
     * Run a call with a valid key of the account; if PVit says it expired (401),
     * renew it once and replay the call.
     *
     * @param  callable(string): Response  $call
     */
    private function authorized(string $account, callable $call): Response
    {
        $response = $this->send(fn () => $call($this->secret($account)));

        if ($response->status() === 401) {
            Cache::forget($this->secretCacheKey($account));
            $response = $this->send(fn () => $call($this->secret($account)));
        }

        return $response;
    }

    /** @throws PvitException */
    private function secret(string $account): string
    {
        $cacheKey = $this->secretCacheKey($account);
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget($cacheKey); // APP_KEY rotated: renew below
            }
        }

        // Form body, not query string: the password must not end up in URLs or proxy logs.
        $response = $this->send(fn () => $this->http()->asForm()
            ->post('/v2/' . $this->config('url_code_secret') . '/renew-secret', [
                'operationAccountCode' => $account,
                'password' => $this->config('secret_password'),
            ]));

        $secret = $response->json('secret');
        if (! $response->successful() || ! is_string($secret) || $secret === '') {
            throw PvitException::authentication($response->status());
        }

        $ttl = max(60, (int) $response->json('expires_in', 3600) - self::SECRET_SAFETY_MARGIN);
        Cache::put($cacheKey, Crypt::encryptString($secret), $ttl);

        return $secret;
    }

    private function secretCacheKey(string $account): string
    {
        return self::SECRET_CACHE_PREFIX . hash('sha256', $account);
    }

    /**
     * @param  callable(): Response  $request
     *
     * @throws PvitException
     */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw PvitException::transport($e);
        }
    }

    private function http(?string $secret = null): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) $this->config('base_url'), '/'))
            ->acceptJson()
            ->timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT);

        return $secret === null ? $request : $request->withHeaders(['X-Secret' => $secret]);
    }

    /**
     * Fail fast on missing credentials instead of sending nulls to PVit.
     *
     * @param  list<string>  $keys
     *
     * @throws PvitException
     */
    private function assertConfigured(array $keys): void
    {
        $missing = array_values(array_filter($keys, fn (string $key) => empty($this->config($key))));

        if ($missing !== []) {
            throw PvitException::configuration($missing);
        }
    }

    /**
     * Redirect URL codes, only when configured: an empty code is left out
     * rather than sent. The return page reads the outcome from the status API
     * instead of trusting the redirect.
     *
     * @return array<string, string>
     */
    private function redirectionCodes(): array
    {
        return array_filter([
            'success_redirection_url_code' => (string) $this->config('success_url_code'),
            'failed_redirection_url_code' => (string) $this->config('failure_url_code'),
        ], fn (string $code) => $code !== '');
    }

    private function config(string $key): mixed
    {
        return config('services.pvit.' . $key);
    }
}
