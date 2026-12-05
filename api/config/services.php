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

    // Recipients (comma-separated) of "Ayuda y sugerencias" emails. Per-env.
    'support' => [
        'notify_to' => array_filter(array_map('trim', explode(',', (string) env('SUPPORT_NOTIFY_EMAILS', '')))),
        // Direct channels Puesta en marcha offers after «Solicitar corrección»
        // and in the instructivo (screen 29). Shown only when set; per-env.
        'whatsapp' => env('SUPPORT_WHATSAPP_NUMBER') ?: null,
        'contact_email' => env('SUPPORT_CONTACT_EMAIL') ?: null,
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // AI teaching assistant (docs/prompts/05-asistente-ia-docente.md). Backend
    // only — the key is never exposed to the client or logged. No hardcoded
    // model default: it must be set per environment to the current Sonnet model
    // (see .env.example).
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL'),
    ],

    // Which AI provider the AI jobs call: 'anthropic' (direct) or 'bedrock'
    // (Claude on Amazon Bedrock, EU). Any other value disables AI.
    'ai' => [
        'provider' => env('AI_PROVIDER', 'anthropic'),
        // Not a budget: the API requires max_tokens, so the jobs send the
        // model's own output ceiling (128K on Sonnet 5.5 and Haiku 5.5) and
        // usage is measured in ai_usage_records instead (decision 30/11/2026).
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 128000),
        // Optional reasoning effort sent as output_config.effort: low, medium,
        // high, xhigh or max. Unset (default): nothing is sent, the model
        // uses its own default. Any other value is ignored.
        'effort' => env('AI_EFFORT'),
        // USD per million tokens, Bedrock EU, keyed by a substring of the
        // model id. Only applied to Bedrock calls (App\Services\AI\AiPricing).
        'prices' => [
            'sonnet-5-5' => ['input' => 2.20, 'output' => 11.00],
            'haiku-5-5' => ['input' => 0.11, 'output' => 0.55],
        ],
    ],

    'bedrock' => [
        // How requests are authenticated: 'api_key' (bearer Bedrock API key,
        // local development) or 'iam' (SigV4 with the environment's AWS
        // credentials — the ECS task role in production, no stored key).
        'auth' => env('BEDROCK_AUTH', 'api_key'),
        'api_key' => env('BEDROCK_API_KEY'),
        'region' => env('BEDROCK_REGION', 'eu-west-1'),
        'model' => env('BEDROCK_MODEL'),
    ],

    // Global brake for the AI reading of student reports (ClickUp 86e3jujgx):
    // when false no school can use it, whatever its own switch says (e.g. the
    // provider is failing or anonymization has a bug).
    'ai_report' => [
        'enabled' => (bool) env('AI_REPORT_INTERPRETATION_ENABLED', true),
    ],

];
