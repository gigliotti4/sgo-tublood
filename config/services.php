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

    // Bot de Telegram para la foto diaria de pedidos pendientes (`pedidos:foto-diaria`).
    // Sin token o sin chat el comando avisa y no manda nada.
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'rpsistemas' => [
        'base_url' => env('RPSISTEMAS_API_BASE_URL', 'https://api.comprobantesonline.com.ar/v2'),
        'token' => env('RPSISTEMAS_API_TOKEN'),
        'page_size' => (int) env('RPSISTEMAS_API_PAGE_SIZE', 100),

        // articulos.php exige una lista de precios para valorizar los artículos,
        // aunque no guardemos precios. Las de Tublood son MANTE, PACO, CAT-A,
        // CAT-B y CAT-C (se consultan en listas_precios.php). Cuál se use no
        // cambia los datos que sí guardamos: código, descripción y stock.
        'lista_precios' => env('RPSISTEMAS_LISTA_PRECIOS', 'CAT-A'),
    ],

];
