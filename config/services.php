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

    'microsoft' => [
        'test_mode' => env('TEST_MODE_MICROSOFT', false),
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET_VALUE'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
        'post_logout_redirect' => env('MICROSOFT_POST_LOGOUT_REDIRECT_URI'),
        'tenant' => env('MICROSOFT_TENANT_ID'),
        'bootstrap_tenant_id' => env('MICROSOFT_BOOTSTRAP_TENANT_ID'),
        'bootstrap_object_id' => env('MICROSOFT_BOOTSTRAP_OBJECT_ID'),
    ],

    'turnstile' => [
        'test_mode' => env('TEST_MODE_TURNSTILE', false),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    'registration_mail' => [
        'enabled' => env('REGISTRATION_MAIL_ENABLED', false),
        'transport' => env('REGISTRATION_MAIL_TRANSPORT', 'disabled'),
        'graph' => [
            'tenant_id' => env('REGISTRATION_GRAPH_TENANT_ID'),
            'client_id' => env('REGISTRATION_GRAPH_CLIENT_ID'),
            'client_secret' => env('REGISTRATION_GRAPH_CLIENT_SECRET'),
        ],
    ],

    'hero' => [
        'enabled' => env('HERO_API_ENABLED', false),
        'base_url' => env('HERO_BASE_URL'),
        'api_key' => env('HERO_API_KEY'),
        'work_enabled' => env('SIGNUP_HERO_WORK_ENABLED', false),
        'capture_enabled' => env('SIGNUP_RESPONSE_CAPTURE_ENABLED', false),
    ],

    'mailchimp' => [
        'enabled' => env('MAILCHIMP_ENABLED', false),
        'api_key' => env('MAILCHIMP_API_KEY'),
        'server_prefix' => env('MAILCHIMP_SERVER_PREFIX'),
        'audience_id' => env('MAILCHIMP_AUDIENCE_ID'),
        'audience_name' => env('MAILCHIMP_AUDIENCE_NAME'),
        'first_name_tag' => env('MAILCHIMP_FIRST_NAME_TAG', 'FNAME'),
        'last_name_tag' => env('MAILCHIMP_LAST_NAME_TAG', 'LNAME'),
    ],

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

];
