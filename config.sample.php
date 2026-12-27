<?php
// Optional: copy to config.php to override defaults.
return [
    // Folder for the SQLite database and sessions. Must be writable by PHP
    // and should not be reachable from the web.
    'data_dir' => __DIR__ . '/data',
    // How long the login lasts (days).
    'session_days' => 30,
    'timezone' => 'Europe/Zurich',

    // Recipe images (optional): API key from https://build.nvidia.com.
    // Leave empty to switch the feature off. Never commit config.php.
    'nvidia_api_key' => '',
    // Images come from Nvidia Cosmos3 Nano. Fewer steps (1-100) are faster but less detailed.
    // 'image_steps' => 50,
];
