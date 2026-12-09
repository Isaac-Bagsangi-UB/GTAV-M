<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Email domain check when an account is created: the domain must receive mail (DNS) and must not be a disposable
    // inbox (Kickbox Open API: free, no key, receives only the domain). Off in tests; see App\Support\EmailDomainChecker.
    'email_check' => [
        'enabled' => env('EMAIL_DOMAIN_CHECK', true),
        'disposable_url' => env('EMAIL_DISPOSABLE_CHECK_URL', 'https://open.kickbox.com/v1/disposable'),
        'timeout' => (int) env('EMAIL_DOMAIN_CHECK_TIMEOUT', 3),
        // Optional: Abstract Email Validation API (adds SMTP mailbox and catch-all checks; receives the full address).
        // Leave the key empty to use only the checks above. Server-side only: never sent to the browser.
        'abstract_key' => env('ABSTRACT_EMAIL_API_KEY'),
        'abstract_url' => env('ABSTRACT_EMAIL_API_URL', 'https://emailvalidation.abstractapi.com/v1/'),
        'abstract_timeout' => (int) env('ABSTRACT_EMAIL_API_TIMEOUT', 6),
    ],

];
