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

    // Singpay — INACTIVE since the switch to PVit (Richard's decision, 2026-12):
    // kept commented for a possible reactivation, see SingpayGateway's docblock.
    // 'singpay' => [
    //     'base_url' => env('SINGPAY_BASE_URL', 'https://gateway.singpay.ga/v1/ext'),
    //     'inquiry_url' => env('SINGPAY_INQUIRY_URL'),
    //     'client_id' => env('SINGPAY_CLIENT_ID'),
    //     'client_secret' => env('SINGPAY_CLIENT_SECRET'),
    //     'wallet_id' => env('SINGPAY_WALLET_ID'),
    //     'disbursement_wallet_id' => env('SINGPAY_DISBURSEMENT_WALLET_ID'),
    // ],

    // PVit (My PVit, API v2 — docs.mypvit.pro): the single payment aggregator.
    // Every value comes from the merchant dashboard (Accounts, APIs, Urls).
    'pvit' => [
        'base_url' => env('PVIT_BASE_URL', 'https://api.mypvit.pro'),
        // Operation accounts (ACC_…) that receive the payments. In production
        // PVit ties an account to one operator, hence one per payment method
        // (keys: App\Enums\PaymentMethod); a method without account is not
        // offered. The lab has a single test account, used for every method
        // while PVIT_LAB=true.
        'account_code' => env('PVIT_ACCOUNT_CODE'),
        'accounts' => [
            'AIRTEL_MONEY' => env('PVIT_ACCOUNT_CODE_AIRTEL'),
            'MOOV_MONEY' => env('PVIT_ACCOUNT_CODE_MOOV'),
            'VISA_MASTERCARD' => env('PVIT_ACCOUNT_CODE_CARD'),
        ],
        // Who may start a card payment: all, admin (to try it for real first)
        // or none. Keep the account set while payments are under way: it is
        // what confirms them.
        'card_access' => env('PVIT_CARD_ACCESS') ?: 'all',
        // Password of the Renew Secret API; the X-Secret key it issues lives 1 h.
        'secret_password' => env('PVIT_SECRET_PASSWORD'),
        // Per-API URL codes.
        'url_code_secret' => env('PVIT_URL_CODE_SECRET'),
        'url_code_link' => env('PVIT_URL_CODE_LINK'),
        'url_code_status' => env('PVIT_URL_CODE_STATUS'),
        // REST and KYC APIs: only the pvit:sandbox-payment command needs them.
        'url_code_payment' => env('PVIT_URL_CODE_PAYMENT'),
        'url_code_kyc' => env('PVIT_URL_CODE_KYC'),
        // Codes of the URLs declared in the dashboard: webhook, success, failure.
        'callback_url_code' => env('PVIT_CALLBACK_URL_CODE'),
        'success_url_code' => env('PVIT_SUCCESS_URL_CODE'),
        'failure_url_code' => env('PVIT_FAILURE_URL_CODE'),
        // Checkout page that opens a short key answered by the link API.
        'checkout_base_url' => env('PVIT_CHECKOUT_BASE_URL') ?: 'https://checkout.mypvit.pro',
        // Lab account wired in: a simulated success would credit a real quote
        // without money received, so only admins may start a charge.
        'lab' => filter_var(env('PVIT_LAB', false), FILTER_VALIDATE_BOOLEAN),
        // Random secret embedded in the webhook URL (/notify/pvit/{token}).
        'webhook_token' => env('PVIT_WEBHOOK_TOKEN'),
        // Who bears the PVit and operator fees: CUSTOMER (decided) or MERCHANT.
        'owner_charge' => env('PVIT_OWNER_CHARGE', 'CUSTOMER'),
    ],

    // Payment amounts.
    'payment' => [
        // Fallback fee for a quote whose service has no price, in FCFA
        // (PaymentAmountResolver charges the service price otherwise).
        'quote_amount' => (float) env('QUOTE_PAYMENT_AMOUNT', 50000),
    ],

];
