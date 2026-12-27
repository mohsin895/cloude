<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

return [
    // First-party SPAs (customer portal, admin) authenticate with session cookies from these domains.
    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', 'localhost:3000,127.0.0.1:3000')),

    // Customer and staff guards are separate; Sanctum checks both for cookie sessions.
    'guard' => [], // bearer tokens only: the Next.js server holds tokens in httpOnly cookies (BFF)

    // Personal access tokens (API keys, mobile) expire; null would mean never.
    'expiration' => env('SANCTUM_TOKEN_EXPIRATION') !== null ? (int) env('SANCTUM_TOKEN_EXPIRATION') : 43200,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'ncl_'),

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],
];
