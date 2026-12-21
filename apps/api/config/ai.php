<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tag translation (ADR-084 #4)
    |--------------------------------------------------------------------------
    |
    | When enabled, a newly-materialized non-dish tag with no known dictionary
    | translation queues a cheap LLM call to fill `name_i18n`. Local-first: the
    | free Ollama engine when it's up, the hosted engine only as a fallback. Off
    | by default so it stays opt-in; enable per-env.
    */
    'translate_tags' => (bool) env('AI_TRANSLATE_TAGS', false),

    // Locales an auto-translated tag is filled for (English is the canonical source).
    'translate_locales' => ['es'],

    /*
    |--------------------------------------------------------------------------
    | Local engine — Ollama
    |--------------------------------------------------------------------------
    |
    | One step of the `auto` chain (see `anthropic.chain`), or the first one when
    | `local_first` is on (ADR-005). `url` is reachable from the queue
    | workers — inside Sail that is host.docker.internal, not localhost.
    */

    'ollama' => [
        'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        'vision_model' => env('OLLAMA_VISION_MODEL', 'qwen2.5-vl:7b'),
        'text_model' => env('OLLAMA_TEXT_MODEL', 'qwen2.5:14b'),
        // Substrings that mark a local tag as vision-capable for the models
        // endpoint (only these are offered to the multimodal picker).
        'vision_tags' => ['vl', 'vision', 'llava'],
        // Generation timeout (a full multimodal extraction is slow).
        'timeout' => (int) env('OLLAMA_TIMEOUT', 180),
        // How long Ollama keeps the model resident after a call. The pipeline
        // makes several calls minutes apart (transcribe → extract → repair
        // loop); the default 5m unload means a later step pays a cold reload
        // that can time out. Keep it warm across a share's processing.
        'keep_alive' => (string) env('OLLAMA_KEEP_ALIVE', '30m'),
        // Health probe: short, and never blocks the pipeline.
        'health_timeout' => (int) env('OLLAMA_HEALTH_TIMEOUT', 2),
        'health_cache_seconds' => (int) env('OLLAMA_HEALTH_CACHE_SECONDS', 30),
        // Guard against a dead host eating the full generation timeout.
        'connect_timeout' => (int) env('OLLAMA_CONNECT_TIMEOUT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Engine order and remote driver
    |--------------------------------------------------------------------------
    |
    | `remote_driver` picks the hosted engine behind the AnalysisEngine seam:
    | `anthropic` (Claude, the default) or `openrouter` (the T-020 engine, kept
    | so a rollback is an env change). `auto` walks the driver's `chain`
    | (Claude: Haiku → Sonnet → local Ollama → Opus, cheapest first).
    | `local_first` restores ADR-005's order: Ollama, then the default model.
    |
    | Switching `remote_driver` changes who receives users' frames, transcript
    | and caption: the privacy policy names the active processor, so update
    | resources/views/legal/privacy/* (and its effective date) in the same change.
    */
    'remote_driver' => env('AI_REMOTE_DRIVER', 'anthropic'),
    // All model calls of one share (hosted + local, repairs included) end
    // within this; it must stay under ExtractPlaceData::$timeout (900s).
    'time_budget_seconds' => (int) env('AI_TIME_BUDGET_SECONDS', 840),
    'local_first' => (bool) env('AI_LOCAL_FIRST', false),

    /*
    |--------------------------------------------------------------------------
    | Remote engine — Anthropic (Claude)
    |--------------------------------------------------------------------------
    |
    | `api_key` is a Claude Console API key. `workspace_id` is only needed when
    | the key is not scoped to a single workspace: it is sent as the
    | `anthropic-workspace-id` header. `effort` controls how hard the model
    | thinks (low|medium|high|xhigh|max) — extraction reads menus, signage and
    | captions at once, so it defaults to `high`. Prices are USD per million
    | tokens, used for the per-run cost cap and to book the real spend from the
    | response's usage (the API reports tokens, not dollars).
    */
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
        // Env-only (never user input): the API key is sent to this host.
        'base_url' => env('ANTHROPIC_BASE_URL'),
        // Used for a remote run nothing else names (local_first's second step).
        'default_model' => env('ANTHROPIC_DEFAULT_MODEL', 'claude-haiku-5-5'),
        // `auto` routing, cheapest first: a step is tried only when the one
        // before it failed or was unsure (min_confidence); `local` is Ollama.
        // Comma-separated in env, e.g. "claude-haiku-5-5,local".
        'chain' => env('AI_ENGINE_CHAIN', 'claude-haiku-5-5,claude-sonnet-5-5,local,claude-opus-5-5'),
        'effort' => env('ANTHROPIC_EFFORT', 'high'),
        // Room for adaptive thinking plus the JSON answer (thinking counts here).
        // Also the cost ceiling of one call: 10k output tokens on Opus 5.5 is $0.20.
        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 10000),
        // Per call. ModelRouter only starts a call (hosted or local, first or
        // repair) that can run to its timeout inside ai.time_budget_seconds.
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 180),
        'max_retries' => (int) env('ANTHROPIC_MAX_RETRIES', 0),
        // Server-side retry on another model if Claude declines for policy
        // reasons (beta). A model without fallback support just runs alone.
        'refusal_fallback' => (bool) env('ANTHROPIC_REFUSAL_FALLBACK', true),

        'curated_models' => [
            [
                'id' => 'claude-opus-5-5',
                'refusal_fallback' => true,
                'display_name' => 'Claude Opus 5.5',
                'supports_json_schema' => false,
                'price_prompt_per_mtok' => 4.00,
                'cache_read_multiplier' => 0.05, // of the prompt price; 0.1 when unset
                'price_completion_per_mtok' => 20.00,
                'cost_class' => 'premium',
            ],
            [
                'id' => 'claude-sonnet-5-5',
                'refusal_fallback' => true,
                'display_name' => 'Claude Sonnet 5.5',
                'supports_json_schema' => false,
                'price_prompt_per_mtok' => 2.00,
                'cache_read_multiplier' => 0.05, // of the prompt price; 0.1 when unset
                'price_completion_per_mtok' => 10.00,
                'cost_class' => 'standard',
            ],
            [
                'id' => 'claude-haiku-5-5',
                // Server-side refusal fallback (beta) — Haiku 5.5 has none.
                'refusal_fallback' => false,
                'display_name' => 'Claude Haiku 5.5',
                'supports_json_schema' => false,
                'price_prompt_per_mtok' => 0.10,
                'price_completion_per_mtok' => 0.50,
                'cost_class' => 'cheap',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Remote engine — OpenRouter (T-020; used when remote_driver=openrouter)
    |--------------------------------------------------------------------------
    */

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        'url' => env('OPENROUTER_URL', 'https://openrouter.ai/api/v1'),
        'default_model' => env('OPENROUTER_DEFAULT_MODEL', 'google/gemini-2.0-flash-001'),
        // `auto` routing (see anthropic.chain): the default model, then Ollama.
        'chain' => env('OPENROUTER_DEFAULT_MODEL', 'google/gemini-2.0-flash-001').',local',
        'timeout' => (int) env('OPENROUTER_TIMEOUT', 180),
        // OpenRouter attribution headers (their convention for app ranking).
        'referer' => env('OPENROUTER_REFERER', env('APP_URL', 'https://reelmap.app')),
        'title' => env('OPENROUTER_TITLE', 'Reelmap'),

        // Curated allowlist — vision-capable, JSON-reliable models the picker may
        // offer (04 §3). Prices are USD per million tokens. `supports_json_schema`
        // gates strict structured-output mode; the pipeline schema-validates the
        // output downstream regardless. Kept small and curated so the picker never
        // offers a model the pipeline can't drive.
        'curated_models' => [
            [
                'id' => 'google/gemini-2.0-flash-001',
                'display_name' => 'Gemini 2.0 Flash',
                'supports_json_schema' => true,
                'price_prompt_per_mtok' => 0.10,
                'price_completion_per_mtok' => 0.40,
                'cost_class' => 'cheap',
            ],
            [
                'id' => 'openai/gpt-4o-mini',
                'display_name' => 'GPT-4o mini',
                'supports_json_schema' => true,
                'price_prompt_per_mtok' => 0.15,
                'price_completion_per_mtok' => 0.60,
                'cost_class' => 'cheap',
            ],
            [
                'id' => 'qwen/qwen2.5-vl-72b-instruct',
                'display_name' => 'Qwen2.5-VL 72B',
                'supports_json_schema' => false,
                'price_prompt_per_mtok' => 0.25,
                'price_completion_per_mtok' => 0.75,
                'cost_class' => 'standard',
            ],
            [
                'id' => 'anthropic/claude-sonnet-4',
                'display_name' => 'Claude Sonnet 4',
                'supports_json_schema' => true,
                'price_prompt_per_mtok' => 3.00,
                'price_completion_per_mtok' => 15.00,
                'cost_class' => 'premium',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cost caps
    |--------------------------------------------------------------------------
    */

    // Per hosted call sequence of ONE model (first call + repairs). Haiku costs
    // ~$0.004 a video, Sonnet ~$0.07; the cap is sized so the last resort, Opus
    // with 12 keyframes at 1568 px, still fits (~$0.23 estimated, ~$0.33 at
    // max_tokens). An `auto` step over the cap is skipped; a pinned model is
    // downgraded to the cheapest curated one.
    'max_cost_per_run' => (float) env('AI_MAX_COST_PER_RUN', 0.35),
    // Per user and day: 100+ videos on Haiku, or one full escalation to Opus.
    // A hosted call only starts if its estimate still fits.
    'daily_user_budget' => (float) env('AI_DAILY_USER_BUDGET', 0.50),

    // Pre-flight estimate of the tokens a run writes (thinking included) and of
    // what one keyframe costs as input. The real cost comes from the usage the
    // provider reports after the call; these only drive the cost cap.
    'estimated_completion_tokens' => (int) env('AI_ESTIMATED_COMPLETION_TOKENS', 6000),
    'estimated_image_tokens' => (int) env('AI_ESTIMATED_IMAGE_TOKENS', 1800),

    // Confidence below this sends the share to the next step of the chain (04 §3).
    'min_confidence' => (float) env('AI_MIN_CONFIDENCE', 0.5),

    // A valid extraction whose overall confidence is below this is parked for
    // human review instead of auto-continuing to publish (04 §5/§7). Lower it in
    // demo/dev where a small local model reports honest-but-modest confidence.
    'min_publish_confidence' => (float) env('AI_MIN_PUBLISH_CONFIDENCE', 0.75),
];
