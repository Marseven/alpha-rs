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
            'services.pvit.account_code' => 'ACC_TEST',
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

    protected function linkResponse(string $url = 'https://checkout.mypvit.pro/PAY1'): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'url' => $url,
            'merchantReferenceId' => 'IGNORED',
            'status' => 'SUCCESS',
            'statusCode' => 200,
        ]);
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
