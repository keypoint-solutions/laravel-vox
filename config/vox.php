<?php

use KeypointSolutions\LaravelVox\Http\Middleware\Authorize;
use KeypointSolutions\LaravelVox\Http\Middleware\HandleInertiaRequests;

return [
    /** Minimum PHP memory limit for Vox pages, writes and commands; null keeps the existing limit. */
    'memory_limit' => env('VOX_MEMORY_LIMIT', '256M'),
    /** Minimum PHP execution time in seconds for the same work; 0 is unlimited, null keeps the existing limit. */
    'time_limit' => env('VOX_TIME_LIMIT', 300),
    'gui' => [
        'enabled' => env('VOX_GUI_ENABLED', true),
    ],
    'routes' => [
        'auto_register' => env('VOX_ROUTES_AUTO_REGISTER', true),
        'prefix' => env('VOX_ROUTES_PREFIX', 'vox'),
    ],
    'features' => [
        'dashboard' => true,
        'sync' => true,
        'manage' => true,
        'publish' => true,
        'audit' => true,
        'settings' => true,
    ],
    'frontend' => [
        'groups' => [
            'mode' => env('VOX_FRONTEND_GROUPS_MODE', 'auto'),
            'values' => env('VOX_FRONTEND_GROUPS', ''),
        ],
        'manifest' => storage_path('vox/frontend.json'),
        'runtime' => [
            'enabled' => env('VOX_FRONTEND_RUNTIME_ENABLED', true),
            'path' => storage_path('vox/frontend-translations'),
            'middleware' => [],
        ],
    ],
    'system' => [
        'middleware' => [
            'web',
            Authorize::class,
            HandleInertiaRequests::class,
        ],
        'bypass_auth_in_local' => env('VOX_BYPASS_AUTH_IN_LOCAL', true),
    ],
    'checkpoints' => [
        'limit' => 50,
    ],
    'database' => [
        'connection' => env('VOX_DB_CONNECTION', 'vox'),
        'path' => env('VOX_DB_PATH', storage_path('vox/vox.sqlite')),
    ],
    'paths' => [
        'lang' => lang_path(),
    ],
    'retained_keys' => [
        'auth.*',
        'pagination.*',
        'passwords.*',
        'validation.*',
        // Laravel uses $validator->getTranslator()->get(), which static translation discovery misses.
        'The given data was invalid.',
    ],
    'dynamic_keys' => [
        'manifest' => storage_path('vox/dynamic.json'),
        'bindings' => [
            // 'enums.user_roles.*' => App\Enums\UserRole::class,
            // 'enums.order_statuses.*' => ['draft', 'submitted', 'paid'],
        ],
    ],
    'parse' => [
        'paths' => [
            '/app',
            '/resources/js',
            '/resources/views',
            '/vendor/laravel/framework/src',
            '/vendor/laravel/cashier/src',
            '/routes',
            '/src',
        ],
        'exclude' => [
            'dist/*',
            '*/dist/*',
            'dist\\*',
            '*\\dist\\*',
        ],
        'extensions' => ['php', 'blade.php', 'js', 'ts', 'vue'],
        'context_lines' => 3,
        'max_occurrences' => 5,
        'add_context_comments' => env('VOX_PARSE_ADD_CONTEXT_COMMENTS', false),
        'add_occurrence_comments' => env('VOX_PARSE_ADD_OCCURRENCE_COMMENTS', false),
        'output' => 'flat',
        'preserve_existing_format' => true,
        'keep_orphan_other_locales_keys' => env('VOX_PARSE_KEEP_ORPHAN_OTHER_LOCALES_KEYS', true),
        'obsolete' => env('VOX_PARSE_OBSOLETE', 'discard'),
        'sort_obsolete_last' => true,
        'escape_unicode' => false,
        'missing_translation_prefix' => env('VOX_MISSING_TRANSLATION_PREFIX', '🚩'),
    ],
    'translate' => [
        // "openai", "claude", "null" for no AI, or a class implementing TranslationDriver.
        'driver' => env('VOX_TRANSLATE_DRIVER', 'openai'),
        'model' => env('VOX_TRANSLATE_MODEL', env('VOX_OPENAI_MODEL', 'gpt-6-luna')),
        'prompt' => env('VOX_TRANSLATE_PROMPT',
            'Translate the user message from :source to :target naturally and idiomatically, as a native speaker would express the same meaning and register in context; do not mirror the source wording. Return only the translation. Preserve Laravel placeholders, tokens, whitespace, line breaks, and all HTML or Markdown markup exactly.'),
        'guidance' => env('VOX_TRANSLATE_GUIDANCE', ''),
        'use_context' => env('VOX_TRANSLATE_USE_CONTEXT', true),
        'terms' => [
            'do_not_translate' => [],
            'fixed' => [],
        ],
        'placeholder_prefixes' => [],
        // Auto discovers locales from the application's lang files (not vendor ones), configured uses values, and
        // callback uses LaravelVox::resolveLocalesUsing() from a service provider, falling back to auto if unset.
        'locales' => [
            'mode' => env('VOX_TRANSLATE_LOCALES_MODE', 'auto'),
            'values' => env('VOX_TRANSLATE_LOCALES', ''),
        ],
        // Auto uses app.locale; locale lists put the base first, then sort by code.
        'base_locale' => env('VOX_TRANSLATE_BASE_LOCALE', 'auto'),
        'providers' => [
            'openai' => [
                'api_key' => env('OPENAI_API_KEY'),
            ],
            'anthropic' => [
                'api_key' => env('ANTHROPIC_API_KEY'),
            ],
        ],
    ],
    'publishing' => [
        // Keep wording published through Vox when a release re-installs language files.
        // null = enabled everywhere except the `local` environment.
        'retain_custom_wording' => env('VOX_RETAIN_CUSTOM_WORDING'),
    ],
    'deployment' => [
        'lock_path' => storage_path('vox/publish.lock'),
    ],
    'sync' => [
        'default_environment' => env('VOX_DEFAULT_SYNC_ENVIRONMENT'),
        'enabled' => env('VOX_SYNC_ENABLED', true),
        'key' => env('VOX_SYNC_KEY'),
        'middleware' => [],
    ],
];
