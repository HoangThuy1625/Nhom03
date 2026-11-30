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

    // AI tạo quiz từ học liệu (gọi từ backend; key chỉ nằm trong .env, không bao giờ gửi tới frontend hay ghi log).
    // Dùng được với mọi endpoint tương thích OpenAI Chat Completions qua OPENAI_BASE_URL. Cấu hình đã kiểm chứng:
    // Google Gemini (endpoint tương thích OpenAI, model gemini-3.5-flash-lite) – xem backend/.env.example.
    // Giá trị mặc định dưới đây (OpenAI chính thức) chỉ dùng khi thiếu biến môi trường và chưa được kiểm chứng.
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 90),
    ],

];
