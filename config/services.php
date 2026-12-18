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

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],

    'jina' => [
        'api_key' => env('JINA_API_KEY'),
    ],

    'fact_check' => [
        'min_score' => env('FACT_CHECK_MIN_SCORE', 60),
        'block_score' => env('FACT_CHECK_BLOCK_SCORE', 40),
        'enabled' => env('FACT_CHECK_ENABLED', true),
    ],

    'google_cse' => [
        'api_key' => env('GOOGLE_CSE_KEY'),
        'search_engine_id' => env('GOOGLE_CSE_ID'),
    ],

    'groq' => [
        'api_key' => env('GROQ_API_KEY', ''),
        'models' => env('GROQ_MODELS', 'openai/gpt-oss-120b,qwen/qwen3.8-27b,openai/gpt-oss-20b'),
    ],

    'openrouter' => [
        'api_key' => env('OPEN_ROUTER_API_KEY', ''),
        'models' => env('OPEN_ROUTER_MODELS', 'google/gemini-2.5-pro,anthropic/claude-3.7-sonnet,google/gemini-2.5-flash,google/gemma-4-26b-a4b-it:free,nvidia/nemotron-3.5-lightning:free,z-ai/glm-5.3:free,google/gemma-4-31b-it:free,openrouter/free'),
        'model' => env('OPEN_ROUTER_MODEL', 'google/gemma-4-26b-a4b-it:free'),
    ],

    'unsplash' => [
        'access_key' => env('UNSPLASH_ACCESS_KEY', ''),
    ],

    'twitter' => [
        'consumer_key' => env('TWITTER_CONSUMER_KEY'),
        'consumer_secret' => env('TWITTER_CONSUMER_SECRET'),
        'access_token' => env('TWITTER_ACCESS_TOKEN'),
        'access_token_secret' => env('TWITTER_ACCESS_TOKEN_SECRET'),
    ],

    'facebook' => [
        'page_id' => env('FACEBOOK_PAGE_ID'),
        'page_access_token' => env('FACEBOOK_PAGE_ACCESS_TOKEN'),
    ],

    'adsterra' => [
        'token' => env('ADSTERRA_TOKEN', ''),
        'banner_host' => env('ADSTERRA_BANNER_HOST', 'www.highrevenueformat.com'),
        'native_host' => env('ADSTERRA_NATIVE_HOST', 'pl30963209.profitableratecpmnetwork.com'),
        'slots' => [
            '728x90' => [
                'key' => env('ADSTERRA_KEY_728X90', '5351e97c7fa92861020cea171d210f37'),
                'width' => 728,
                'height' => 90,
                'format' => 'iframe',
            ],
            '300x250' => [
                'key' => env('ADSTERRA_KEY_300X250', 'd5390ab66cbf843a7c8856eac366fa0c'),
                'width' => 300,
                'height' => 250,
                'format' => 'iframe',
            ],
            '320x50' => [
                'key' => env('ADSTERRA_KEY_320X50', '4741ff08a43b225c9b04d0dd691bb4a8'),
                'width' => 320,
                'height' => 50,
                'format' => 'iframe',
            ],
            'native' => [
                'key' => env('ADSTERRA_KEY_NATIVE', 'f4ad6816bc06a0f9cf718573d2d3884e'),
                'width' => 728,
                'height' => 90,
                'format' => 'native',
            ],
        ],
    ],
];
