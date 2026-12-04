<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    |
    | Request limits enforced by the named rate limiters registered in
    | AppServiceProvider. They protect against abuse and runaway clients; they
    | are deliberately generous so normal use (including teachers trying the AI
    | assistant many times) never hits them. Tune per environment via env vars.
    |
    */

    // Global fallback for every API route, per user (per IP when unauthenticated).
    'api_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 600),

    // AI-assistant generations (POST /groups/{group}/assistant/generate).
    // Each generation takes a minute or two, so a person never reaches the
    // per-user limit; it only stops scripts or loops. The per-school limit is a
    // safety ceiling on total cost.
    'ai_generate_per_user_per_hour' => (int) env('AI_GENERATE_PER_USER_PER_HOUR', 60),
    'ai_generate_per_school_per_hour' => (int) env('AI_GENERATE_PER_SCHOOL_PER_HOUR', 600),

];
