<?php

return [

    'streaming' => [
        'secret' => env('TFLIX_STREAM_SECRET'),
        'trackers' => env('TFLIX_STREAM_TRACKER_URLS', 'udp://tracker.opentrackr.org:1337/announce,udp://tracker.demonii.com:1337/announce,udp://tracker.openbittorrent.com:6969/announce,udp://tracker.torrent.eu.org:451/announce,udp://exodus.desync.com:6969/announce,udp://open.stealth.si:80/announce,udp://tracker.dler.org:6969/announce'),
    ],

    // Correo(s) del superadmin (separados por comas): designa administradores y la película destacada. Vacío: no hay superadmin.
    // Asistente de TFlix: NVIDIA NIM (API compatible con OpenAI). La clave solo vive en el servidor (.env).
    'nim' => [
        'key' => env('NVIDIA_NIM_API_KEY'),
        'url' => env('NVIDIA_NIM_URL', 'https://integrate.api.nvidia.com/v1'),
        'modelo' => env('NVIDIA_NIM_MODELO', 'nvidia/nemotron-3-ultra-550b-a55b'),
    ],

    'superadmin_email' => env('TFLIX_SUPERADMIN_EMAIL', ''),

    'node' => [
        'binary' => env('NODE_BINARY', 'node'),
    ],

    'tmdb' => [
        'key' => env('TMDB_API_KEY'),
    ],

    'opensubtitles' => [
        'key' => env('OPENSUBTITLES_API_KEY'),
        'usuario' => env('OPENSUBTITLES_USERNAME'),
        'password' => env('OPENSUBTITLES_PASSWORD'),
    ],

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

    'youtube' => [
        'key' => env('YOUTUBE_API_KEY'),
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
