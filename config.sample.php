<?php
// Optional: copy to config.php to override defaults.
return [
    // Folder for the SQLite database and sessions. Must be writable by PHP
    // and should not be reachable from the web.
    'data_dir' => __DIR__ . '/data',
    // How long the login lasts (days).
    'session_days' => 30,
    'timezone' => 'Europe/Zurich',

    // Recipe images (optional) via Cloudflare Workers AI.
    // Dashboard > Workers AI > Use REST API: account ID and a Workers AI API token.
    // Leave empty to switch the feature off. Never commit config.php.
    'cloudflare_account_id' => '',
    'cloudflare_api_token' => '',
    // Image model. FLUX.2 [klein] 9B gives more detail and costs about 15 times as much.
    // 'image_model' => '@cf/black-forest-labs/flux-2-klein-9b',
];
