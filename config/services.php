<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'singpay' => [
        'base_url' => env('SINGPAY_BASE_URL', 'https://gateway.singpay.ga/v1/ext'),
        'inquiry_url' => env('SINGPAY_INQUIRY_URL'),
        'client_id' => env('SINGPAY_CLIENT_ID'),
        'client_secret' => env('SINGPAY_CLIENT_SECRET'),
        'wallet_id' => env('SINGPAY_WALLET_ID'),
        'disbursement_wallet_id' => env('SINGPAY_DISBURSEMENT_WALLET_ID'),
    ],

    // PVit (My PVit, API v2 — docs.mypvit.pro): the single payment aggregator.
    // Every value comes from the merchant dashboard (Accounts, APIs, Urls).
    'pvit' => [
        'base_url' => env('PVIT_BASE_URL', 'https://api.mypvit.pro'),
        // Operation account (ACC_…) that receives the payments.
        'account_code' => env('PVIT_ACCOUNT_CODE'),
        // Password of the Renew Secret API; the X-Secret key it issues lives 1 h.
        'secret_password' => env('PVIT_SECRET_PASSWORD'),
        // Per-API URL codes.
        'url_code_secret' => env('PVIT_URL_CODE_SECRET'),
        'url_code_link' => env('PVIT_URL_CODE_LINK'),
        'url_code_status' => env('PVIT_URL_CODE_STATUS'),
        // Codes of the URLs declared in the dashboard: webhook, success, failure.
        'callback_url_code' => env('PVIT_CALLBACK_URL_CODE'),
        'success_url_code' => env('PVIT_SUCCESS_URL_CODE'),
        'failure_url_code' => env('PVIT_FAILURE_URL_CODE'),
        // Random secret embedded in the webhook URL (/notify/pvit/{token}).
        'webhook_token' => env('PVIT_WEBHOOK_TOKEN'),
        // Who bears the PVit and operator fees: CUSTOMER (decided) or MERCHANT.
        'owner_charge' => env('PVIT_OWNER_CHARGE', 'CUSTOMER'),
    ],

    // Shared secret used to authenticate incoming payment webhooks (HMAC).
    'payment' => [
        'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
        // Flat fee charged for a quote (devis) request, in FCFA.
        'quote_amount' => (float) env('QUOTE_PAYMENT_AMOUNT', 50000),
        // When true, settle a webhook only after a server-to-server inquiry
        // confirms the transaction (do not trust the payload alone).
        'require_provider_inquiry' => (bool) env('PAYMENT_REQUIRE_PROVIDER_INQUIRY', false),
    ],

];
