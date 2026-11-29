<?php

declare(strict_types=1);

return [
    /*
    | Content Studio (ADR-0011). Post images live on a private disk and are only streamed to signed-in users.
    | Never point this at a public disk.
    */
    'disk' => env('CONTENT_DISK', 'local'),

    /*
    | AI copy drafts (phase 3). Off unless a provider is configured: the manual workflow never depends on it.
    |
    | provider: none | fake | openai_compatible. "fake" writes deterministic drafts for local demos and tests and
    | is refused in production. "openai_compatible" calls POST {base_url}/chat/completions, e.g. DeepSeek at
    | https://api.deepseek.com, or OpenAI, OpenRouter, or another compatible gateway.
    |
    | Prices (USD per million tokens) are optional and only estimate cost in the records. There is no spending
    | limit in the application: set one at the provider.
    */
    'ai' => [
        'copy' => [
            'provider' => env('CONTENT_TEXT_PROVIDER', 'none'),
            'base_url' => env('CONTENT_TEXT_BASE_URL'),
            'api_key' => env('CONTENT_TEXT_API_KEY'),
            'model' => env('CONTENT_TEXT_MODEL'),
            'price_input_per_million' => (float) env('CONTENT_TEXT_PRICE_INPUT', 0),
            'price_output_per_million' => (float) env('CONTENT_TEXT_PRICE_OUTPUT', 0),
            // Models that may be chosen in Pengaturan AI: "model,model" or, with optional prices for the cost record,
            // "model:input-price:output-price". Empty: only CONTENT_TEXT_MODEL.
            'models' => env('CONTENT_TEXT_MODELS', ''),
            'timeout_seconds' => (int) env('CONTENT_TEXT_TIMEOUT', 60),
            'max_output_tokens' => (int) env('CONTENT_TEXT_MAX_OUTPUT_TOKENS', 1500),
            // Calls per run: the first try plus retries after a timeout, rate limit, server error, or invalid output.
            'max_attempts' => (int) env('CONTENT_TEXT_MAX_ATTEMPTS', 2),
        ],
        // Interactive interview that proposes (but never saves) a Brand Knowledge document.
        'brand_knowledge' => [
            'max_output_tokens' => (int) env('CONTENT_BRAND_KNOWLEDGE_MAX_OUTPUT_TOKENS', 3000),
        ],
        // After this many provider failures in a row within the window, new requests wait until it passes.
        'circuit' => ['failures' => 3, 'minutes' => 10],
        // Kept apart from anything payment-related; run with: php artisan queue:work --queue=content-ai
        'queue' => env('CONTENT_AI_QUEUE', 'content-ai'),
    ],

    // Domain policy for research sources. Blocked domains are dropped; an allowlist, when set, is the only source.
    // Post images (ADR-0022): an AI background inside a brand template from resources/content-brands/<CODE>/.
    'images' => [
        // none: template-only images; fake: local and tests, no cost; kelontong: KelontongAI's Image API.
        'provider' => env('CONTENT_IMAGE_PROVIDER', 'none'),
        'base_url' => env('CONTENT_IMAGE_BASE_URL', 'https://api.kelontongai.id/v1'),
        'api_key' => env('CONTENT_IMAGE_API_KEY'),
        'model' => env('CONTENT_IMAGE_MODEL', 'gpt-image-2.5'),
        'ratio' => env('CONTENT_IMAGE_RATIO', 'portrait'),
        // Candidates per request with a background; a template-only request makes one.
        'candidates' => 2,
        'timeout_seconds' => (int) env('CONTENT_IMAGE_TIMEOUT', 90),
        // How long a 202 (still processing) is followed before the candidate counts as failed.
        'poll_seconds' => (int) env('CONTENT_IMAGE_POLL_SECONDS', 120),
        'rupiah_per_coin' => (int) env('CONTENT_IMAGE_RUPIAH_PER_COIN', 300),
        // Coins one image is expected to cost, to refuse a request the budget cannot cover before it is made.
        'coins_per_image' => (float) env('CONTENT_IMAGE_COINS_PER_IMAGE', 1),
        'monthly_budget_rupiah' => (int) env('CONTENT_IMAGE_MONTHLY_BUDGET', 50000),
        // rsvg (librsvg on the server and in CI) or fake (a plain PNG, for tests and a Mac without librsvg).
        'renderer' => env('CONTENT_IMAGE_RENDERER', 'rsvg'),
        'rsvg_convert' => env('CONTENT_RSVG_CONVERT', 'rsvg-convert'),
    ],

    'research' => [
        'blocked_domains' => array_filter(explode(',', (string) env('CONTENT_RESEARCH_BLOCKED_DOMAINS', ''))),
        'allowed_domains' => array_filter(explode(',', (string) env('CONTENT_RESEARCH_ALLOWED_DOMAINS', ''))),
        // Lower trust: anyone can publish there.
        'user_generated_domains' => ['reddit.com', 'quora.com', 'medium.com', 'blogspot.com', 'wordpress.com', 'kaskus.co.id', 'facebook.com', 'instagram.com', 'tiktok.com', 'x.com', 'twitter.com', 'youtube.com', 'threads.net', 'linkedin.com'],
        // Official: government, education, and the brands' own sites.
        'official_suffixes' => ['go.id', 'ac.id', 'sch.id', 'prasetyawebworks.web.id', 'prasetyawebworks.com'],
        'summary_max_chars' => 600,
    ],
    // Hermes internal tool API (ADR-0019). Off: every /api/internal/* route is a 404. Never commit `true`.
    'hermes' => [
        'enabled' => (bool) env('CONTENT_HERMES_ENABLED', false),
        'token_abilities' => ['content:read', 'content:research', 'content:plan', 'content:draft'],
        // Technical limits per agent run, copied onto the run at start. There is no cost limit (ADR-0019 §3).
        'max_tool_calls_per_run' => (int) env('CONTENT_HERMES_MAX_TOOL_CALLS', 60),
        'max_run_minutes' => (int) env('CONTENT_HERMES_MAX_RUN_MINUTES', 30),
    ],
    // Manual sources: the server fetches a page title only within these limits.
    'reader' => [
        'timeout_seconds' => 8,
        'max_bytes' => 524_288,
        'max_redirects' => 3,
    ],
];
