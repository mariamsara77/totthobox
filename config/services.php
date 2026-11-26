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

    'holiday_api' => [
        'key' => env('HOLIDAY_API_KEY'),
    ],

    'google' => [
        // Existing Google OAuth configuration
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),

        // Google Indexing API
        'indexing_key' => env(
            'GOOGLE_INDEXING_CREDENTIALS_PATH',
            'storage/app/google-credentials.json'
        ),

        'indexing_credentials' => env(
            'GOOGLE_INDEXING_CREDENTIALS_PATH',
            'storage/app/google-credentials.json'
        ),

        'indexing_daily_quota' => (int) env(
            'GOOGLE_INDEXING_DAILY_QUOTA',
            200
        ),

        'indexing_allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(
                ',',
                env(
                    'GOOGLE_INDEXING_ALLOWED_HOSTS',
                    'totthobox.com,www.totthobox.com'
                )
            )
        ))),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT'),
        'app_id' => env('FACEBOOK_APP_ID'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI'),
    ],

    'news_scraper' => [
        'proxy' => env('NEWS_SCRAPER_PROXY'),
    ],

    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
    ],

    'ai' => [
        'groq' => env('GROQ_API_KEY'),
        'gemini' => env('GEMINI_API_KEY'),
        'cerebras' => env('CEREBRAS_API_KEY'),
        'mistral' => env('MISTRAL_API_KEY'),
        'huggingface' => env('HUGGINGFACE_API_KEY'),
    ],

    'unsplash' => [
        'access_key' => env('UNSPLASH_ACCESS_KEY'),
    ],
    'youtube' => [
        'api_key' => env('YOUTUBE_API_KEY'),
    ],

    'libreoffice' => [
        'binary' => env('LIBREOFFICE_BINARY_PATH', '/usr/bin/soffice'),
    ],

    'ffmpeg' => [
        'binary' => env('FFMPEG_BINARY', '/usr/bin/ffmpeg'),
        'ffprobe' => env('FFPROBE_BINARY', '/usr/bin/ffprobe'),
    ],

    'cloudconvert' => [
        'api_key' => env('CLOUDCONVERT_API_KEY'),
    ],

];
