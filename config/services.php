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

    // Inbound worker sync from Applicant Entry (POST /api/applicant-entry/workers).
    'applicant_entry' => [
        // Shared secret sent by Applicant Entry in the X-Api-Key header. Empty = endpoint disabled.
        'api_key' => env('APPLICANT_ENTRY_API_KEY'),
        // System account recorded as creator/updater of synced workers. It is inactive and cannot log in.
        'sync_user_email' => env('APPLICANT_ENTRY_SYNC_USER_EMAIL', 'applicant-entry-sync@system.invalid'),
        'max_batch' => (int) env('APPLICANT_ENTRY_SYNC_MAX_BATCH', 500),

        // BHC Brunei -> Applicant Entry: worker edits sent back to the linked applicant.
        // While push_enabled is false, edits are marked "pending" but nothing is sent.
        'push_enabled' => (bool) env('APPLICANT_ENTRY_PUSH_ENABLED', false),
        // Full HTTPS URL, e.g. https://applicantentry.bd2bnvisa.com/api/bhc/workers
        'push_url' => env('APPLICANT_ENTRY_PUSH_URL'),
        // Same secret as BHC_INBOUND_API_KEY in Applicant Entry's .env (not the key above).
        'push_api_key' => env('APPLICANT_ENTRY_PUSH_API_KEY'),
        'push_chunk_size' => (int) env('APPLICANT_ENTRY_PUSH_CHUNK_SIZE', 100),
        'push_timeout' => (int) env('APPLICANT_ENTRY_PUSH_TIMEOUT', 30),
        'push_queue' => env('APPLICANT_ENTRY_PUSH_QUEUE', 'applicant-entry-push'),
    ],

];
