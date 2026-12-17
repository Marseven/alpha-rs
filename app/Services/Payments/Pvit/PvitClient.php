<?php

declare(strict_types=1);

namespace App\Services\Payments\Pvit;

use App\Exceptions\PvitException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTP client for the PVit API v2 (docs.mypvit.pro).
 *
 * Every call is authenticated by an X-Secret key that PVit issues for one hour
 * through the Renew Secret API. The key is cached encrypted, renewed five
 * minutes before it expires, and renewed once more if PVit answers 401.
 * Neither the key nor the rotation password is ever logged or put in a URL.
 */
final class PvitClient
{
    /** Seconds to wait for PVit (explicit, never the framework default). */
    private const TIMEOUT = 20;

    private const CONNECT_TIMEOUT = 10;

    private const SECRET_CACHE_KEY = 'pvit:secret';

    /** Renew the key this many seconds before PVit expires it. */
    private const SECRET_SAFETY_MARGIN = 300;

    /**
     * Ask PVit for a hosted checkout page (service WEB: the client chooses
     * Airtel Money or Moov Money on PVit's page).
     *
     * @return string the https checkout URL to redirect the client to
     *
     * @throws PvitException
     */
    public function createPaymentLink(string $reference, int $amount, string $product): string
    {
        $this->assertConfigured([
            'base_url', 'account_code', 'secret_password', 'url_code_secret', 'url_code_link', 'callback_url_code',
        ]);

        $response = $this->authorized(fn (string $secret) => $this->http($secret)
            ->withHeaders(['X-Callback-MediaType' => 'application/json'])
            ->post('/' . $this->config('url_code_link') . '/link', [
                'amount' => $amount,
                'reference' => $reference,
                'service' => 'WEB',
                'product' => $product,
                'transaction_type' => 'PAYMENT',
                'merchant_operation_account_code' => $this->config('account_code'),
                'callback_url_code' => $this->config('callback_url_code'),
                'owner_charge' => $this->config('owner_charge'),
                'owner_charge_operator' => $this->config('owner_charge'),
            ] + $this->redirectionCodes()));

        $url = $response->json('url');

        // A decodable body is not a success: PVit answers errors in JSON too.
        if (! $response->successful() || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw PvitException::gateway('link', $response->status(), Str::limit($response->body(), 300));
        }

        return $url;
    }

    /**
     * Server-to-server status of a transaction, by our merchant reference.
     *
     * @return array<string, mixed> PVit body: status (PENDING|SUCCESS|FAILED|AMBIGUOUS), amount, operator…
     *
     * @throws PvitException
     */
    public function transactionStatus(string $reference): array
    {
        $this->assertConfigured(['base_url', 'account_code', 'secret_password', 'url_code_secret', 'url_code_status']);

        $response = $this->authorized(fn (string $secret) => $this->http($secret)
            ->get('/' . $this->config('url_code_status') . '/status', [
                'transactionId' => $reference,
                'accountOperationCode' => $this->config('account_code'),
                'transactionOperation' => 'PAYMENT',
            ]));

        if (! $response->successful() || ! is_array($response->json())) {
            throw PvitException::gateway('status', $response->status(), Str::limit($response->body(), 300));
        }

        return $response->json();
    }

    /**
     * Run a call with a valid key; if PVit says it expired (401), renew it once
     * and replay the call.
     *
     * @param  callable(string): Response  $call
     */
    private function authorized(callable $call): Response
    {
        $response = $this->send(fn () => $call($this->secret()));

        if ($response->status() === 401) {
            Cache::forget(self::SECRET_CACHE_KEY);
            $response = $this->send(fn () => $call($this->secret()));
        }

        return $response;
    }

    /** @throws PvitException */
    private function secret(): string
    {
        $cached = Cache::get(self::SECRET_CACHE_KEY);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget(self::SECRET_CACHE_KEY); // APP_KEY rotated: renew below
            }
        }

        // Form body, not query string: the password must not end up in URLs or proxy logs.
        $response = $this->send(fn () => $this->http()->asForm()
            ->post('/v2/' . $this->config('url_code_secret') . '/renew-secret', [
                'operationAccountCode' => $this->config('account_code'),
                'password' => $this->config('secret_password'),
            ]));

        $secret = $response->json('secret');
        if (! $response->successful() || ! is_string($secret) || $secret === '') {
            throw PvitException::authentication($response->status());
        }

        $ttl = max(60, (int) $response->json('expires_in', 3600) - self::SECRET_SAFETY_MARGIN);
        Cache::put(self::SECRET_CACHE_KEY, Crypt::encryptString($secret), $ttl);

        return $secret;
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
     * Redirect URL codes, only when configured. They could not be created in
     * the PVit dashboard (production, 2026-12-17): an empty code is left out
     * rather than sent, and the return page reads the outcome from the status
     * API instead of trusting the redirect.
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
