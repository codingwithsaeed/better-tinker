<?php

declare(strict_types=1);

return [
    'app_name' => 'Better Tinker',
    'version' => '1.1.0',
    'host' => getenv('BETTER_TINKER_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('BETTER_TINKER_PORT') ?: 4040),
    // Optional fixed access token; when empty and the bind is not loopback a
    // token is generated into storage/auth_token on first use.
    'auth_token' => getenv('BETTER_TINKER_TOKEN') ?: '',
    'default_project_path' => getenv('BETTER_TINKER_DEFAULT_PATH') ?: '',
    'default_docker_container' => getenv('BETTER_TINKER_DOCKER_CONTAINER') ?: '',
    'default_timeout_seconds' => (int) (getenv('BETTER_TINKER_TIMEOUT') ?: 30),
    'storage_dir' => getenv('BETTER_TINKER_STORAGE_DIR') ?: (__DIR__ . '/../storage'),
    // Optional shortcut shown in the folder browser ("Projects").
    'projects_root' => getenv('BETTER_TINKER_PROJECTS_ROOT') ?: '',
    // Comma-separated directories the folder browser may traverse. Empty means
    // default path + projects root + home + /workspace.
    'browse_roots' => getenv('BETTER_TINKER_BROWSE_ROOTS') ?: '',
    // Upper bound for JSON request bodies (2 MB).
    'max_request_bytes' => 2 * 1024 * 1024,
    'max_history_items' => 100,
    'max_magic_hits_per_line' => 50,
    'max_serialized_depth' => 6,
    'max_collection_items' => 100,
];
