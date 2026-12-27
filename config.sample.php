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
    // Model from the Nvidia catalog and its number of steps.
    // 'image_model' => 'black-forest-labs/flux.3-image-klein',
    // 'image_steps' => 50,
];
