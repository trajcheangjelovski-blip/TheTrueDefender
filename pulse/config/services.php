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

    // AI news rewriter (OpenAI). Leave the key blank to run the pipeline
    // with a safe stub rewriter until you're ready to enable live rewriting.
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'editor_enabled' => env('PULSE_OPENAI_EDITOR_ENABLED', false),
        'editor_key' => env('PULSE_OPENAI_EDITOR_KEY'),
        'editor_model' => env('PULSE_OPENAI_EDITOR_MODEL', 'gpt-5.4'),
        'editor_reasoning' => env('PULSE_OPENAI_EDITOR_REASONING', 'low'),
        'editor_max_tokens' => (int) env('PULSE_OPENAI_EDITOR_MAX_TOKENS', 3000),
        // Half-price Flex tier (slower, sometimes refused; a refusal skips the editor). Off unless the model supports it.
        'editor_flex' => (bool) env('PULSE_OPENAI_EDITOR_FLEX', false),
        // Hard monthly limit for the editor's OpenAI spend (admin setting openai_editor_monthly_usd wins).
        'editor_monthly_usd' => (float) env('PULSE_OPENAI_EDITOR_MONTHLY_USD', 9),
        // Let the editor ask for up to two extra SearXNG searches (never a paid search). Off by default;
        // everything here is overridden by Admin → Settings → OpenAI Editor, which needs no restart.
        'editor_research' => (bool) env('PULSE_OPENAI_EDITOR_RESEARCH', false),
        // cascade: editor_first_model reviews every article, editor_model gives a second opinion where it is unsure.
        'editor_strategy' => env('PULSE_OPENAI_EDITOR_STRATEGY', 'cascade'),
        'editor_first_model' => env('PULSE_OPENAI_EDITOR_FIRST_MODEL', 'gpt-5.4-mini'),
        // OpenAI-compatible server. Default OpenAI; local Ollama: http://host.docker.internal:11434/v1
        'base_url' => env('PULSE_AI_BASE_URL', 'https://api.openai.com/v1'),
        'local_model' => env('PULSE_AI_LOCAL_MODEL', 'qwen3.5:9b-q8_0'),
        'local_embedding_model' => env('PULSE_AI_LOCAL_EMBEDDING_MODEL', 'qwen3-embedding:0.6b'),
        'local_timeout' => (int) env('PULSE_AI_LOCAL_TIMEOUT', 1800),
        // Article WRITING model (and the default for small utility calls).
        'model' => env('PULSE_AI_MODEL', 'gpt-5.4-mini'),
        // Research analysis and independent fact-checking — separate, stronger model.
        'research_model' => env('PULSE_AI_RESEARCH_MODEL', 'gpt-5.4'),
        'research_reasoning' => env('PULSE_AI_RESEARCH_REASONING', 'medium'),
        'fact_check_model' => env('PULSE_AI_FACT_CHECK_MODEL', 'gpt-5.4'),
        'fact_check_reasoning' => env('PULSE_AI_FACT_CHECK_REASONING', 'medium'),
        'image_model' => env('PULSE_AI_IMAGE_MODEL', 'dall-e-3'),
    ],

    // External editorial worker → publish bridge. A Claude Code agent (running on
    // an always-on machine) does the scan/research/write/fact-check/SEO work and
    // POSTs finished articles to /api/publish with this bearer token. Leave the
    // token blank to keep the endpoint closed (every request is rejected).
    // min_seo (0 = off): if > 0, an article whose SEO score is below it is held as
    // a draft instead of published, so only well-optimized stories go live.
    'publish_api' => [
        'token' => env('PUBLISH_API_TOKEN'),
        'min_seo' => (int) env('PUBLISH_API_MIN_SEO', 0),
    ],

    // Open-web research (find other outlets' coverage of a story and synthesize it).
    // provider: 'brave' (X-Subscription-Token) or 'google' (Programmable Search + cx).
    // Configure the key/provider in Admin → AI & Ads Settings or via env.
    'web_search' => [
        'provider' => env('WEB_SEARCH_PROVIDER', 'brave'),
        'key' => env('WEB_SEARCH_KEY'),
        'cx' => env('GOOGLE_CSE_CX'),
    ],

    // Google AdSense. Leave client blank until approved — ad slots render
    // nothing in production (and a labeled placeholder in local dev).
    'adsense' => [
        'client' => env('ADSENSE_CLIENT'),                    // e.g. ca-pub-1234567890123456
        'slot_article' => env('ADSENSE_SLOT_ARTICLE'),        // in-article (fluid) unit
        'slot_display' => env('ADSENSE_SLOT_DISPLAY'),        // responsive display unit
    ],

    // Google Search Console — real ranking data (avg position, clicks, impressions).
    // Prefer setting these in Admin → AI & Ads Settings; env is a fallback.
    'gsc' => [
        'property' => env('GSC_PROPERTY'),                    // sc-domain:example.com or https://example.com/
        'service_account' => env('GSC_SERVICE_ACCOUNT_JSON'), // full service-account JSON key
    ],

];
