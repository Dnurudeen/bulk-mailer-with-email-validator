<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Email Validation Configuration
    |--------------------------------------------------------------------------
    |
    | This file contains configuration options for the advanced email
    | validation system including timeouts, API settings, and validation rules.
    |
    */

    'timeout' => env('EMAIL_VALIDATION_TIMEOUT', 15),
    'max_retries' => env('EMAIL_VALIDATION_MAX_RETRIES', 2),
    'cache_ttl' => env('EMAIL_VALIDATION_CACHE_TTL', 3600), // 1 hour
    'parallel_checks' => env('EMAIL_VALIDATION_PARALLEL_CHECKS', true),
    'risk_threshold' => env('EMAIL_VALIDATION_RISK_THRESHOLD', 70),

    /*
    |--------------------------------------------------------------------------
    | SMTP Validation Settings
    |--------------------------------------------------------------------------
    */
    'smtp_enabled' => env('EMAIL_VALIDATION_SMTP_ENABLED', true),
    'smtp' => [
        'timeout' => env('EMAIL_VALIDATION_SMTP_TIMEOUT', 10),
        'connection_timeout' => env('EMAIL_VALIDATION_SMTP_CONNECTION_TIMEOUT', 5),
        'from_email' => env('EMAIL_VALIDATION_SMTP_FROM', 'validator@' . parse_url(config('app.url'), PHP_URL_HOST)),
        'helo_domain' => env('EMAIL_VALIDATION_SMTP_HELO_DOMAIN', parse_url(config('app.url'), PHP_URL_HOST)),
        'max_connections_per_domain' => env('EMAIL_VALIDATION_SMTP_MAX_CONNECTIONS', 3),
        'retry_count' => env('EMAIL_VALIDATION_SMTP_RETRY_COUNT', 2),
        'parallel_checks' => env('EMAIL_VALIDATION_SMTP_PARALLEL_CHECKS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Disposable Email Detection Settings
    |--------------------------------------------------------------------------
    */
    'disposable_check_enabled' => env('EMAIL_VALIDATION_DISPOSABLE_ENABLED', true),
    'disposable' => [
        'use_local_list' => env('EMAIL_VALIDATION_DISPOSABLE_LOCAL_LIST', true),
        'use_api' => env('EMAIL_VALIDATION_DISPOSABLE_API', true),
        'cache_ttl' => env('EMAIL_VALIDATION_DISPOSABLE_CACHE_TTL', 86400), // 24 hours
        'timeout' => env('EMAIL_VALIDATION_DISPOSABLE_TIMEOUT', 5),
        'kickbox_api_key' => env('KICKBOX_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third-party API Settings
    |--------------------------------------------------------------------------
    */
    'apis' => [
        'hunter' => [
            'enabled' => env('HUNTER_IO_ENABLED', false),
            'api_key' => env('HUNTER_IO_API_KEY'),
            'endpoint' => 'https://api.hunter.io/v2/email-verifier',
        ],
        'zerobounce' => [
            'enabled' => env('ZEROBOUNCE_ENABLED', false),
            'api_key' => env('ZEROBOUNCE_API_KEY'),
            'endpoint' => 'https://api.zerobounce.net/v2/validate',
        ],
        'abstract' => [
            'enabled' => env('ABSTRACT_API_ENABLED', false),
            'api_key' => env('ABSTRACT_API_KEY'),
            'endpoint' => 'https://emailvalidation.abstractapi.com/v1/',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance Settings
    |--------------------------------------------------------------------------
    */
    'performance' => [
        'batch_size' => env('EMAIL_VALIDATION_BATCH_SIZE', 100),
        'concurrent_jobs' => env('EMAIL_VALIDATION_CONCURRENT_JOBS', 5),
        'memory_limit' => env('EMAIL_VALIDATION_MEMORY_LIMIT', '256M'),
        'rate_limit' => env('EMAIL_VALIDATION_RATE_LIMIT', 60), // per minute
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging and Monitoring
    |--------------------------------------------------------------------------
    */
    'logging' => [
        'enabled' => env('EMAIL_VALIDATION_LOGGING', true),
        'level' => env('EMAIL_VALIDATION_LOG_LEVEL', 'info'),
        'channel' => env('EMAIL_VALIDATION_LOG_CHANNEL', 'single'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Rules
    |--------------------------------------------------------------------------
    */
    'rules' => [
        'allow_role_accounts' => env('EMAIL_VALIDATION_ALLOW_ROLE_ACCOUNTS', false),
        'allow_catch_all' => env('EMAIL_VALIDATION_ALLOW_CATCH_ALL', true),
        'allow_disposable' => env('EMAIL_VALIDATION_ALLOW_DISPOSABLE', false),
        'min_domain_reputation' => env('EMAIL_VALIDATION_MIN_DOMAIN_REPUTATION', 50),
    ],
];
