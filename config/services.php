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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Smart Contract Collector — Python collector paths
    |--------------------------------------------------------------------------
    |
    | Only file-system paths, no secrets. The Etherscan API key is never
    | stored here — it stays in .env as ETHERSCAN_API_KEY and is read
    | directly from the environment when the collector is actually run.
    |
    | Neither value needs to be set at all: App\Services\CollectorService
    | falls back to auto-detecting a Python interpreter (see
    | App\Services\PythonInterpreterDetector) and to
    | base_path('collector/collect_etherscan.py') for the script when both
    | this config and the admin-panel setting are empty — that is what
    | keeps the project deployable to a new machine without editing a
    | stored path by hand.
    |
    | COLLECTOR_SCRIPT is the current name for the script override.
    | COLLECTOR_PATH is kept as a legacy alias so an existing .env from
    | before this option was renamed keeps working unchanged.
    |
    */

    'collector' => [
        'python' => env('COLLECTOR_PYTHON'),
        'path' => env('COLLECTOR_SCRIPT', env('COLLECTOR_PATH')),
    ],

];
