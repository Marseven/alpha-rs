<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Support\Facades\Http;

/**
 * Sandbox-like PVit configuration and HTTP fakes, following the contract of
 * docs.mypvit.pro (API v2): renew-secret, payment link, transaction status.
 */
trait ConfiguresPvit
{
    protected string $pvitSecret = 'sk_test_0000';

    protected function configurePvit(): void
    {
        config([
            'services.pvit.base_url' => 'https://api.pvit.test',
            'services.pvit.account_code' => 'ACC_TEST', // lab account
            'services.pvit.accounts.AIRTEL_MONEY' => 'ACC_AIRTEL',
            'services.pvit.accounts.MOOV_MONEY' => 'ACC_MOOV',
            'services.pvit.secret_password' => 'rotation-password',
            'services.pvit.url_code_secret' => 'SECRETCODE',
            'services.pvit.url_code_link' => 'LINKCODE',
            'services.pvit.url_code_status' => 'STATUSCODE',
            'services.pvit.callback_url_code' => 'CALLBACK1',
            'services.pvit.success_url_code' => 'SUCCESS1',
            'services.pvit.failure_url_code' => 'FAILURE1',
            'services.pvit.owner_charge' => 'CUSTOMER',
            'services.pvit.webhook_token' => 'webhook-token-test',
        ]);
    }

    protected function secretResponse(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'operation_account_code' => 'ACC_TEST',
            'secret' => $this->pvitSecret,
            'expires_in' => 3600,
        ]);
    }

    /**
     * Link answer as PVit sent it in production (2026-12-17): snake_case keys,
     * status_code as a string, our reference echoed back. An override set to
     * null removes the key.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function linkResponse(mixed $url = 'https://checkout.mypvit.pro/PAY1', array $overrides = []): \Closure
    {
        return fn (\Illuminate\Http\Client\Request $request) => Http::response(array_filter([
            'status' => 'SUCCESS',
            'status_code' => '200',
            'merchant_reference_id' => $request['reference'],
            'url' => $url,
            ...$overrides,
        ], fn (mixed $value) => $value !== null));
    }

    protected function statusResponse(string $status, float $amount, string $reference): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'date' => '15/12/2026 12:00:00',
            'status' => $status,
            'amount' => $amount,
            'fees' => 3.5,
            'operator' => 'AIRTEL_MONEY',
            'merchant_reference_id' => $reference,
            'customer_account_number' => '074111111',
            'merchant_operation_account_code' => 'ACC_TEST',
        ]);
    }
}
